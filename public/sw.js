var CACHE_VERSION = 'rahima-erp-static-v20261228h';

function isCacheableStaticRequest(request) {
    if (request.method !== 'GET' || request.mode === 'navigate') {
        return false;
    }

    var accept = request.headers ? (request.headers.get('accept') || '') : '';
    if (accept.indexOf('text/html') !== -1) {
        return false;
    }

    var url;
    try {
        url = new URL(request.url);
    } catch (e) {
        return false;
    }

    if (url.origin !== self.location.origin) {
        return false;
    }

    var path = url.pathname;

    // Never cache HTML pages, login/auth pages, Livewire, ERP data, public tracking, or private/storage endpoints
    if (
        path === '/' ||
        path.indexOf('/erp') === 0 ||
        path.indexOf('/login') === 0 ||
        path.indexOf('/logout') === 0 ||
        path.indexOf('/livewire') === 0 ||
        path.indexOf('/track-order') === 0 ||
        path.indexOf('/storage') === 0
    ) {
        return false;
    }

    // Cache-first ONLY for versioned static assets, icons, and webmanifest
    return (
        path.indexOf('/build/') === 0 ||
        path.indexOf('/js/filament/') === 0 ||
        path.indexOf('/css/filament/') === 0 ||
        path.indexOf('/js/erp-notifications.js') === 0 ||
        path.indexOf('/images/') === 0 ||
        path.indexOf('/sounds/') === 0 ||
        path === '/manifest.webmanifest'
    );
}

self.addEventListener('install', function (event) {
    self.skipWaiting();
});

self.addEventListener('message', function (event) {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(
                keys.map(function (key) {
                    if (key !== CACHE_VERSION) {
                        return caches.delete(key);
                    }
                    return Promise.resolve();
                })
            );
        }).then(function () {
            return self.clients.claim();
        })
    );
});

self.addEventListener('fetch', function (event) {
    if (!isCacheableStaticRequest(event.request)) {
        return; // Network-only for HTML, Livewire, /erp/*, /track-order, private files
    }

    event.respondWith(
        caches.open(CACHE_VERSION).then(function (cache) {
            return cache.match(event.request).then(function (cached) {
                if (cached) {
                    return cached;
                }

                return fetch(event.request).then(function (response) {
                    if (response && response.status === 200 && response.type === 'basic') {
                        cache.put(event.request, response.clone());
                    }
                    return response;
                });
            });
        })
    );
});

self.addEventListener('push', function (event) {
    var data = {};
    if (event.data) {
        try {
            data = event.data.json();
        } catch (e) {
            data = { title: 'Rahima ERP', body: event.data.text() };
        }
    }

    var title = data.title || 'Rahima ERP';
    var options = {
        body: data.body || 'New update in Rahima ERP',
        icon: data.icon || '/images/icon-192.png',
        badge: data.badge || '/images/icon-192.png',
        tag: data.tag || ('erp-push-' + Date.now()),
        renotify: true,
        silent: false,
        vibrate: [200, 100, 200],
        data: {
            url: data.url || '/erp/erp-notifications'
        }
    };

    event.waitUntil(
        self.registration.showNotification(title, options)
    );
});

self.addEventListener('pushsubscriptionchange', function (event) {
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
            clientList.forEach(function (client) {
                client.postMessage({ type: 'ERP_PUSH_RESUBSCRIBE' });
            });
        })
    );
});

self.addEventListener('notificationclick', function (event) {
    event.notification.close();

    var targetUrl = (event.notification && event.notification.data && event.notification.data.url)
        ? event.notification.data.url
        : '/erp/erp-notifications';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
            for (var i = 0; i < clientList.length; i++) {
                var client = clientList[i];
                if ('focus' in client) {
                    return client.focus().then(function (focused) {
                        if (focused && 'navigate' in focused) {
                            return focused.navigate(targetUrl);
                        }
                        return focused;
                    });
                }
            }

            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }
        })
    );
});
