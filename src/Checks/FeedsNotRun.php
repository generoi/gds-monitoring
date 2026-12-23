<?php

namespace GeneroWP\Monitoring\Checks;

use GeneroWP\Monitoring\Site;

/**
 * Active feeds that never ran for recent entries: turned off on the add-on's
 * side, stuck in Gravity Forms' background queue, broken before they could
 * record an error. Entries 1 to 24 hours old, so a feed processed in the
 * background has had its time; a conditional feed counts only entries that
 * meet its condition, as its add-on judges it.
 *
 * Not counted: entries from before the feed was first seen active (Gravity
 * Forms keeps no date for a feed). An entry restored from spam is counted:
 * Gravity Forms runs its feeds when it's marked not spam.
 */
final class FeedsNotRun implements Scheduled
{
    public const GRACE = HOUR_IN_SECONDS;

    public const WINDOW = DAY_IN_SECONDS;

    /** Per site: when each active feed was first seen active. */
    public const SEEN = 'gds_monitoring_feeds_seen';

    public function perSite(): bool
    {
        return true;
    }

    public function run(int $now): void
    {
        if (! class_exists('GFAPI') || ! class_exists('GFAddOn') || ! Site::gravityForms()) {
            return;
        }

        $feeds = \GFAPI::get_feeds(null, null, null, true);
        if (! is_array($feeds)) {
            // None active (a WP_Error): one switched on later starts over.
            delete_option(self::SEEN);

            return;
        }

        // Feeds no longer active are forgotten: switched on again, they start over.
        $known = get_option(self::SEEN, []);
        $known = is_array($known) ? $known : [];
        $seen = [];
        foreach ($feeds as $feed) {
            $seen[(int) $feed['id']] = (int) ($known[(int) $feed['id']] ?? $now);
        }
        if ($seen !== $known) {
            update_option(self::SEEN, $seen, false);
        }

        $addons = [];
        /** @var array<int,list<array{array<string,mixed>,\GFFeedAddOn}>> $byForm */
        $byForm = [];
        foreach ($feeds as $feed) {
            $slug = (string) $feed['addon_slug'];
            if (! array_key_exists($slug, $addons)) {
                $addon = \GFAddOn::get_addon_by_slug($slug);
                $addons[$slug] = $addon instanceof \GFFeedAddOn && Site::active($addon->get_path()) ? $addon : null;
            }
            if ($addons[$slug] === null) {
                continue;
            }
            $byForm[(int) $feed['form_id']][] = [$feed, $addons[$slug]];
        }

        foreach ($byForm as $formId => $formFeeds) {
            $form = \GFAPI::get_form($formId);
            if (! is_array($form) || empty($form['is_active']) || ! empty($form['is_trash'])) {
                continue;
            }

            $minSince = min(array_map(static fn (array $item): int => $seen[(int) $item[0]['id']], $formFeeds));
            $candidates = $this->candidates($formId, $now, $minSince);
            if (! $candidates) {
                continue;
            }

            $feedIds = array_map(static fn (array $item): int => (int) $item[0]['id'], $formFeeds);
            [$processed, $statuses] = $this->feedRuns(
                array_map(static fn (array $item): int => (int) $item[0]['id'], $candidates),
                $feedIds
            );

            foreach ($formFeeds as [$feed, $addon]) {
                [$missed, $due] = $this->missed($feed, $form, $addon, $candidates, $processed, $statuses, $seen[(int) $feed['id']]);
                if ($missed > 0) {
                    Reports::write('gform', sprintf(
                        'feed not run form %d feed %d (%s): %d of %d entries in the last 24 h',
                        (int) $form['id'],
                        (int) $feed['id'],
                        (string) $feed['addon_slug'],
                        $missed,
                        $due
                    ), 'feed-'.$feed['id'], $now, critical: true);
                }
            }
        }
    }

    /**
     * Active entries in the (GRACE, WINDOW] window for one form, fetched once
     * for all active feeds on that form.
     *
     * @return list<array{array<string,mixed>,int}>
     */
    private function candidates(int $formId, int $now, int $minSince): array
    {
        $from = max($now - self::WINDOW, $minSince);
        // Two-hour margin around site-timezone conversion (DST fall-back safe);
        // the exact window is enforced below against date_created (UTC).
        $entries = \GFAPI::get_entries(
            $formId,
            [
                'status' => 'active',
                'start_date' => get_date_from_gmt(gmdate('Y-m-d H:i:s', $from - 2 * HOUR_IN_SECONDS)),
            ],
            ['key' => 'date_created', 'direction' => 'DESC'],
            ['offset' => 0, 'page_size' => 500]
        );
        if (! is_array($entries)) {
            return [];
        }

        $candidates = [];
        foreach ($entries as $entry) {
            $created = (int) strtotime($entry['date_created'].' UTC');
            $age = $now - $created;
            if ($age < self::GRACE || $age > self::WINDOW || $created < $minSince) {
                continue;
            }
            $candidates[] = [$entry, $created];
        }

        return $candidates;
    }

    /**
     * Batch-loads processed_feeds and feed_<id>_status entry meta for all
     * candidate entries in one query. Gravity Forms' async feed processor
     * writes processed_feeds only on success, while feed_<id>_status is
     * recorded whenever a feed runs (including failures).
     *
     * @param  list<int>  $entryIds
     * @param  list<int>  $feedIds
     * @return array{array<int,array<string,list<int>>>,array<int,array<int,true>>}
     */
    private function feedRuns(array $entryIds, array $feedIds): array
    {
        global $wpdb;

        if (! $entryIds || ! class_exists('GFFormsModel')) {
            return [[], []];
        }

        $statusKeys = [];
        foreach ($feedIds as $feedId) {
            $statusKeys['feed_'.$feedId.'_status'] = $feedId;
        }
        $metaKeys = array_merge(['processed_feeds'], array_keys($statusKeys));

        $table = \GFFormsModel::get_entry_meta_table_name();
        $keyPlaceholders = implode(', ', array_fill(0, count($metaKeys), '%s'));
        $entryPlaceholders = implode(', ', array_fill(0, count($entryIds), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT entry_id, meta_key, meta_value FROM {$table} WHERE meta_key IN ({$keyPlaceholders}) AND entry_id IN ({$entryPlaceholders})",
            array_merge($metaKeys, $entryIds)
        ));

        $processed = [];
        $statuses = [];
        foreach ($rows as $row) {
            $entryId = (int) $row->entry_id;
            if ($row->meta_key !== 'processed_feeds') {
                if (isset($statusKeys[$row->meta_key]) && (string) $row->meta_value !== '') {
                    $statuses[$entryId][$statusKeys[$row->meta_key]] = true;
                }

                continue;
            }

            $value = is_serialized($row->meta_value)
                ? @unserialize($row->meta_value, ['allowed_classes' => false])
                : $row->meta_value;
            if (! is_array($value)) {
                continue;
            }
            $bySlug = [];
            foreach ($value as $slug => $ids) {
                if (is_array($ids)) {
                    $bySlug[(string) $slug] = array_map('intval', $ids);
                }
            }
            $processed[$entryId] = $bySlug;
        }

        return [$processed, $statuses];
    }

    /**
     * How many entries of the window the feed should have run for, and of
     * those how many it didn't.
     *
     * @param  array<string,mixed>  $feed
     * @param  array<string,mixed>  $form
     * @param  list<array{array<string,mixed>,int}>  $candidates
     * @param  array<int,array<string,list<int>>>  $processed
     * @param  array<int,array<int,true>>  $statuses
     * @return array{int,int}
     */
    private function missed(array $feed, array $form, \GFFeedAddOn $addon, array $candidates, array $processed, array $statuses, int $since): array
    {
        $missed = $due = 0;
        $slug = (string) $feed['addon_slug'];
        $feedId = (int) $feed['id'];
        foreach ($candidates as [$entry, $created]) {
            if ($created < $since || ! $addon->is_feed_condition_met($feed, $form, $entry)) {
                continue;
            }
            $due++;
            $entryId = (int) $entry['id'];
            $ran = $processed[$entryId][$slug] ?? [];
            if (! in_array($feedId, $ran, true) && ! isset($statuses[$entryId][$feedId])) {
                $missed++;
            }
        }

        return [$missed, $due];
    }
}
