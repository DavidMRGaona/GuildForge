{{-- Usage analytics in the panel (core#942): one visit per page load, with the address as the route
     writes it (never a record), the Filament page as its title and a `page` event alongside. --}}
<script>
    (() => {
        const config = @js($config);
        const legacyDoNotTrack = window.doNotTrack === '1' || navigator.doNotTrack === '1';
        if (navigator.globalPrivacyControl === true || legacyDoNotTrack || window.umami) {
            return;
        }

        // The last barrier: only visits, events and identify calls, always with this page's address
        // and title; another page of the site is never named as a referrer, another site by its origin
        window.usageAnalyticsBeforeSend = (type, payload) => {
            if (type !== 'event' && type !== 'identify') {
                return false;
            }

            let referrer = '';
            try {
                const from = payload.referrer ? new URL(payload.referrer, window.location.origin) : null;
                referrer = from && from.origin !== window.location.origin && /^https?:$/.test(from.protocol)
                    ? `${from.origin}/`
                    : '';
            } catch {
                referrer = '';
            }

            return { ...payload, url: config.url, referrer, title: config.page };
        };

        const script = document.createElement('script');
        script.src = config.scriptUrl;
        script.defer = true;
        const attributes = {
            'data-website-id': config.websiteId,
            'data-host-url': config.hostUrl,
            'data-auto-track': 'false',
            'data-do-not-track': 'true',
            'data-exclude-search': 'true',
            'data-exclude-hash': 'true',
            'data-domains': config.domain,
            'data-before-send': 'usageAnalyticsBeforeSend',
        };
        for (const [name, value] of Object.entries(attributes)) {
            script.setAttribute(name, value);
        }

        script.addEventListener('load', async () => {
            const umami = window.umami;
            if (!umami) {
                return;
            }

            try {
                if (config.pseudonym) {
                    await umami.identify(config.pseudonym, { audience: config.audience });
                }
                await umami.track((props) => ({ ...props, url: config.url, title: config.page }));
                await umami.track('page', { module: config.module, page: config.page, audience: config.audience });
            } catch {
                // Analytics never breaks the panel
            }
        });

        document.head.appendChild(script);
    })();
</script>
