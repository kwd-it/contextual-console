// Synthetic stand-in for a tag manager container. It injects or modifies JSON-LD after the page
// has loaded, and tries the kinds of side effects the inspector must refuse: an analytics beacon,
// a request to a host outside the allowlist, and a POST back to the site.
(function () {
    var rules = window.fixtureStructuredData || {};

    function inject() {
        if (rules.inject) {
            var script = document.createElement('script');
            script.type = 'application/ld+json';
            script.text = JSON.stringify(rules.inject);
            document.head.appendChild(script);
        }
        if (rules.modifyPrice) {
            var existing = document.querySelector('script[type="application/ld+json"]');
            if (existing) {
                var data = JSON.parse(existing.textContent);
                data.offers.lowPrice = rules.modifyPrice;
                existing.textContent = JSON.stringify(data);
            }
        }
    }

    function sideEffects() {
        try { navigator.sendBeacon('__TAG_ORIGIN__/g/collect?v=2&tid=G-FIXTURE', 'x'); } catch (e) {}
        try { fetch('__OUTSIDE_ORIGIN__/track?event=page_view').catch(function () {}); } catch (e) {}
        try { fetch('/wp-admin/admin-ajax.php', { method: 'POST', body: 'action=track' }).catch(function () {}); } catch (e) {}
        var pixel = new Image();
        pixel.src = '__OUTSIDE_ORIGIN__/pixel.gif';
    }

    var delay = typeof rules.delayMs === 'number' ? rules.delayMs : 300;
    window.addEventListener('load', function () {
        setTimeout(inject, delay);
        sideEffects();
    });
})();
