{{-- Usage analytics in the panel (core#942): one visit per page load, with the address as the route
     writes it (never a record), the Filament page as its title and a `core.page.viewed` event
     alongside (core#943). --}}
<script>
    (() => {
        const config = @js($config);
        const legacyDoNotTrack = window.doNotTrack === '1' || navigator.doNotTrack === '1';
        if (navigator.globalPrivacyControl === true || legacyDoNotTrack || window.umami) {
            return;
        }

        // The last barrier: only visits, declared events (core#943) and identify calls, always with
        // this page's address and title; another page of the site is never named as a referrer,
        // another site by its origin
        const declared = (name) => typeof name === 'string' && Object.prototype.hasOwnProperty.call(config.events, name);
        window.usageAnalyticsBeforeSend = (type, payload) => {
            // Errors (core#954) only through the rules of the site's own frames and fixed phrases
            // (utils/analytics/errors.ts); until they load, or with the setting off, none leaves
            if (type === 'error') {
                return config.captureErrors && typeof window.usageAnalyticsCleanError === 'function'
                    ? window.usageAnalyticsCleanError(payload, {
                        path: config.url,
                        component: config.page,
                        module: config.module,
                        audience: config.audience,
                    })
                    : false;
            }

            if (type !== 'event' && type !== 'identify') {
                return false;
            }

            if (type === 'event' && payload.name !== undefined && !declared(payload.name)) {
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

            const cleaned = { ...payload, url: config.url, referrer, title: config.page };
            if (type === 'identify') {
                cleaned.data = { audience: config.audience };
            } else if (payload.name === undefined) {
                delete cleaned.data;
            } else {
                // The panel sends only the page event: its page, module, audience and origin
                cleaned.data = { module: config.module, page: config.page, audience: config.audience, origin: 'staff' };
            }

            return cleaned;
        };

        const start = (errors) => {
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
            'data-errors': errors ? 'true' : 'false',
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
                await umami.track('core.page.viewed', { module: config.module, page: config.page, audience: config.audience, origin: 'staff' });
            } catch {
                // Analytics never breaks the panel
            }
        });

        document.head.appendChild(script);
        };

        // The error rules load first: Umami captures errors from the moment it runs
        if (config.captureErrors && config.errorFilterUrl) {
            import(config.errorFilterUrl).then(
                () => start(typeof window.usageAnalyticsCleanError === 'function'),
                () => start(false),
            );
        } else {
            start(false);
        }
    })();
</script>
