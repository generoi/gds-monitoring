// End-to-end tests only: a site script that throws once the page has loaded.
window.addEventListener('load', function () {
    document.querySelector('#gds-e2e-missing').click();
});
