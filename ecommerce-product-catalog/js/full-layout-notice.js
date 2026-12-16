/* global icEpcFullLayoutNotice */
(function (config) {
    'use strict';
    const editModeHash = '#' + encodeURIComponent(config.editModeTarget);
    function revealEditMode() {
        if (window.location.hash === editModeHash) {
            document.getElementById(config.editModeTarget)?.scrollIntoView({block: 'center', inline: 'nearest'});
        }
    }

    // Wait for settings layout and browser scroll restoration after navigation.
    if (document.readyState === 'complete') {
        window.requestAnimationFrame(revealEditMode);
    } else {
        window.addEventListener('load', () => window.requestAnimationFrame(revealEditMode), {once: true});
    }
    window.addEventListener('hashchange', revealEditMode);

    document.addEventListener('click', function (event) {
        const settingsLink = event.target.closest?.('.ic-epc-full-layout-notice a.button-primary');
        if (settingsLink?.href === window.location.href) {
            window.requestAnimationFrame(revealEditMode);
        }
        if (!event.target.closest?.('.ic-epc-full-layout-notice .notice-dismiss')) {
            return;
        }
        fetch(config.ajaxUrl, {
            method: 'POST',
            keepalive: true,
            body: new URLSearchParams({action: config.action, _wpnonce: config.nonce})
        }).catch(() => {});
    }, true);
})(icEpcFullLayoutNotice);
