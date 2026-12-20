(function () {
    var root = document.getElementById('erp-live-alert-root');
    if (!root) {
        return;
    }

    var liveUrl = root.getAttribute('data-live-url');
    var userId = root.getAttribute('data-user-id') || '0';
    var logoUrl = root.getAttribute('data-logo-url') || '/images/logo.jpg';
    var notifListUrl = root.getAttribute('data-notif-list-url') || '/erp/erp-notifications';
    var baseDocTitle = document.title.replace(/^\(\d+\+?\)\s*/, '');

    var storageLastKey = 'erp_notif_last_id_' + userId;
    var storagePromptDismissedKey = 'erp_notif_prompt_dismissed_' + userId;
    var swRegistration = null;
    var audioCtx = null;
    var isPolling = false;
    var pollTimer = null;
    var lastPollAt = 0;
    var lastUnreadCount = null;
    var channel = ('BroadcastChannel' in window) ? new BroadcastChannel('erp_live_notifications_' + userId) : null;

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js', { scope: '/' })
            .then(function (reg) {
                swRegistration = reg;
            })
            .catch(function () {});
    }

    function ensureAudioContext() {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) {
            return null;
        }
        if (!audioCtx) {
            audioCtx = new Ctx();
        }
        if (audioCtx.state === 'suspended') {
            audioCtx.resume().catch(function () {});
        }
        return audioCtx;
    }

    function unlockAudioOnce() {
        ensureAudioContext();
    }

    document.addEventListener('pointerdown', unlockAudioOnce, { passive: true });
    document.addEventListener('keydown', unlockAudioOnce, { passive: true });

    function playAlertChime() {
        try {
            var ctx = ensureAudioContext();
            if (!ctx || ctx.state !== 'running') {
                return;
            }

            var now = ctx.currentTime;
            var tones = [
                { freq: 880.0, start: 0.0, duration: 0.14 },
                { freq: 1174.66, start: 0.13, duration: 0.24 },
            ];

            tones.forEach(function (tone) {
                var osc = ctx.createOscillator();
                var gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(tone.freq, now + tone.start);

                gain.gain.setValueAtTime(0.0001, now + tone.start);
                gain.gain.exponentialRampToValueAtTime(0.22, now + tone.start + 0.02);
                gain.gain.exponentialRampToValueAtTime(0.0001, now + tone.start + tone.duration);

                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now + tone.start);
                osc.stop(now + tone.start + tone.duration + 0.02);
            });
        } catch (e) {}
    }

    function vibrateDevice() {
        if ('vibrate' in navigator) {
            try {
                navigator.vibrate([180, 90, 220]);
            } catch (e) {}
        }
    }

    function showSystemNotification(item) {
        if (!('Notification' in window) || Notification.permission !== 'granted') {
            return;
        }

        var options = {
            body: item.message || 'Tap to view details',
            icon: logoUrl,
            badge: logoUrl,
            tag: 'erp-notif-' + item.id,
            renotify: true,
            silent: false,
            vibrate: [120, 60, 140],
            actions: [
                { action: 'open', title: item.entity_type === 'order' ? 'View Order' : 'Open' },
            ],
            data: { url: item.url || notifListUrl },
        };

        if (swRegistration && typeof swRegistration.showNotification === 'function') {
            swRegistration.showNotification(item.title || 'Rahima ERP Alert', options).catch(function () {});
            return;
        }

        try {
            var desktopNotif = new Notification(item.title || 'Rahima ERP Alert', options);
            desktopNotif.onclick = function () {
                window.focus();
                window.location.href = item.url || notifListUrl;
                desktopNotif.close();
            };
        } catch (e) {}
    }

    function showTopToast(item) {
        var stack = document.getElementById('erp-toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.id = 'erp-toast-stack';
            stack.className = 'erp-toast-stack';
            document.body.appendChild(stack);
        }

        var card = document.createElement('div');
        card.className = 'erp-toast-card';
        card.setAttribute('role', 'alert');

        var link = document.createElement('a');
        link.href = item.url || notifListUrl;
        link.className = 'erp-toast-link';

        var avatarWrap = document.createElement('div');
        avatarWrap.className = 'erp-toast-avatar-wrap';

        var avatar = document.createElement('img');
        avatar.src = logoUrl;
        avatar.alt = 'ERP';
        avatar.className = 'erp-toast-avatar';

        var liveDot = document.createElement('span');
        liveDot.className = 'erp-toast-dot';

        avatarWrap.appendChild(avatar);
        avatarWrap.appendChild(liveDot);

        var body = document.createElement('div');
        body.className = 'erp-toast-body';

        var header = document.createElement('div');
        header.className = 'erp-toast-header';

        var titleEl = document.createElement('span');
        titleEl.className = 'erp-toast-title';
        titleEl.textContent = item.title || 'New ERP Alert';

        var timeEl = document.createElement('span');
        timeEl.className = 'erp-toast-time';
        timeEl.textContent = item.time_dhaka || 'Now';

        header.appendChild(titleEl);
        header.appendChild(timeEl);

        var msgEl = document.createElement('div');
        msgEl.className = 'erp-toast-message';
        msgEl.textContent = item.message || '';

        var ctaEl = document.createElement('div');
        ctaEl.className = 'erp-toast-cta';
        ctaEl.textContent = item.entity_type === 'order' ? 'Open Order →' : 'View →';

        body.appendChild(header);
        body.appendChild(msgEl);
        body.appendChild(ctaEl);

        link.appendChild(avatarWrap);
        link.appendChild(body);

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'erp-toast-close';
        closeBtn.setAttribute('aria-label', 'Dismiss alert');
        closeBtn.textContent = '×';
        closeBtn.addEventListener('click', function (ev) {
            ev.preventDefault();
            ev.stopPropagation();
            card.remove();
        });

        card.appendChild(link);
        card.appendChild(closeBtn);
        stack.prepend(card);

        setTimeout(function () {
            if (card.parentNode) {
                card.classList.add('is-leaving');
                setTimeout(function () {
                    if (card.parentNode) {
                        card.remove();
                    }
                }, 250);
            }
        }, 9000);
    }

    function updatePermissionBanner() {
        var promptEl = document.getElementById('erp-notif-permission-bar');
        if (!promptEl) {
            return;
        }

        if (!('Notification' in window) || Notification.permission !== 'default' || localStorage.getItem(storagePromptDismissedKey) === '1') {
            promptEl.style.display = 'none';
            return;
        }

        promptEl.style.display = 'flex';
    }

    var enableBtn = document.getElementById('erp-enable-alerts-btn');
    if (enableBtn) {
        enableBtn.addEventListener('click', function () {
            ensureAudioContext();
            if ('Notification' in window && Notification.permission === 'default') {
                Notification.requestPermission().then(function (perm) {
                    updatePermissionBanner();
                    if (perm === 'granted') {
                        playAlertChime();
                        showTopToast({
                            id: 'test',
                            title: 'Alerts & Sound Activated',
                            message: 'You will now receive popup alerts & chime sound for new orders.',
                            entity_type: 'system',
                            url: notifListUrl,
                            time_dhaka: 'Now',
                        });
                    }
                }).catch(function () {
                    updatePermissionBanner();
                });
            } else {
                playAlertChime();
                updatePermissionBanner();
            }
        });
    }

    var dismissBtn = document.getElementById('erp-dismiss-alerts-btn');
    if (dismissBtn) {
        dismissBtn.addEventListener('click', function () {
            localStorage.setItem(storagePromptDismissedKey, '1');
            updatePermissionBanner();
        });
    }

    function syncDocumentTitle(unreadCount) {
        var count = Number(unreadCount || 0);
        if (count > 0) {
            var label = count > 99 ? '99+' : String(count);
            document.title = '(' + label + ') ' + baseDocTitle;
            if (typeof navigator.setAppBadge === 'function') {
                navigator.setAppBadge(count).catch(function () {});
            }
        } else {
            document.title = baseDocTitle;
            if (typeof navigator.clearAppBadge === 'function') {
                navigator.clearAppBadge().catch(function () {});
            }
        }
    }

    function syncSidebarBadge(unreadCount) {
        var count = Number(unreadCount || 0);
        var displayText = count > 99 ? '99+' : String(count);
        var mobileDisplayText = count > 9 ? '9+' : String(count);
        var links = document.querySelectorAll('a[href*="/erp-notifications"]');

        links.forEach(function (link) {
            // Bottom nav has its own corner badge (#erp-mobile-menu-badge)
            if (link.closest('.erp-mobile-bottom-nav')) {
                return;
            }

            var badge = link.querySelector('.fi-badge, .erp-live-nav-badge');

            if (!badge && count > 0) {
                var wrapper = document.createElement('span');
                wrapper.className = 'erp-live-nav-badge-wrap';
                badge = document.createElement('span');
                badge.className = 'erp-live-nav-badge';
                wrapper.appendChild(badge);
                link.appendChild(wrapper);
            }

            if (!badge) {
                return;
            }

            var container = badge.closest('.erp-live-nav-badge-wrap') || badge.parentElement || badge;
            if (count > 0) {
                badge.textContent = displayText;
                if (container !== link) {
                    container.style.display = '';
                }
                badge.style.display = '';
            } else {
                if (container !== link && !container.classList.contains('fi-sidebar-item-button')) {
                    container.style.display = 'none';
                }
                badge.style.display = 'none';
            }
        });

        var mobileMenuBadge = document.getElementById('erp-mobile-menu-badge');
        if (mobileMenuBadge) {
            if (count > 0) {
                mobileMenuBadge.textContent = mobileDisplayText;
                mobileMenuBadge.style.display = 'inline-flex';
            } else {
                mobileMenuBadge.textContent = '';
                mobileMenuBadge.style.display = 'none';
            }
        }

        syncDocumentTitle(count);
    }

    function refreshOpenNotificationsPage(unreadCount, hasNewItems) {
        var onNotificationsPage = window.location.pathname.indexOf('/erp-notifications') !== -1;
        var countChanged = lastUnreadCount !== null && Number(unreadCount) !== Number(lastUnreadCount);

        if (onNotificationsPage && (hasNewItems || countChanged) && window.Livewire && typeof window.Livewire.dispatch === 'function') {
            try {
                window.Livewire.dispatch('erp-refresh-notifications');
            } catch (e) {}
        }
    }

    function dispatchNewAlerts(items, unreadCount, broadcast) {
        if (!items || !items.length) {
            return;
        }

        var maxId = Number(localStorage.getItem(storageLastKey) || 0);
        items.forEach(function (item) {
            if (Number(item.id) > maxId) {
                maxId = Number(item.id);
            }
            showTopToast(item);
            showSystemNotification(item);
        });

        localStorage.setItem(storageLastKey, String(maxId));
        playAlertChime();
        vibrateDevice();

        if (broadcast && channel) {
            try {
                channel.postMessage({ type: 'sync', latestId: maxId, unreadCount: unreadCount });
            } catch (e) {}
        }
    }

    if (channel) {
        channel.onmessage = function (ev) {
            if (!ev || !ev.data) {
                return;
            }
            if (ev.data.type === 'sync') {
                if (ev.data.latestId) {
                    var current = Number(localStorage.getItem(storageLastKey) || 0);
                    if (Number(ev.data.latestId) > current) {
                        localStorage.setItem(storageLastKey, String(ev.data.latestId));
                    }
                }
                if (typeof ev.data.unreadCount !== 'undefined') {
                    syncSidebarBadge(ev.data.unreadCount);
                    refreshOpenNotificationsPage(ev.data.unreadCount, false);
                    lastUnreadCount = Number(ev.data.unreadCount);
                }
            }
        };
    }

    function pollNotifications() {
        if (isPolling || !liveUrl) {
            return;
        }
        isPolling = true;
        lastPollAt = Date.now();

        var rawSaved = localStorage.getItem(storageLastKey);
        var isFirstSync = rawSaved === null;
        var savedId = Number(rawSaved || 0);
        var separator = liveUrl.indexOf('?') === -1 ? '?' : '&';
        var requestUrl = isFirstSync
            ? (liveUrl + separator + 'init=1')
            : (liveUrl + separator + 'since_id=' + encodeURIComponent(String(savedId)));

        fetch(requestUrl, {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        })
            .then(function (res) {
                if (res.status === 401) {
                    if (pollTimer) {
                        clearInterval(pollTimer);
                        pollTimer = null;
                    }
                    return null;
                }
                if (!res.ok) {
                    return null;
                }
                return res.json();
            })
            .then(function (data) {
                if (!data) {
                    return;
                }

                var unreadCount = Number(data.unread_count || 0);
                var serverLatest = Number(data.latest_id || 0);

                syncSidebarBadge(unreadCount);

                if (isFirstSync || serverLatest < savedId) {
                    localStorage.setItem(storageLastKey, String(serverLatest));
                    refreshOpenNotificationsPage(unreadCount, false);
                    lastUnreadCount = unreadCount;
                    return;
                }

                var hasNew = Array.isArray(data.items) && data.items.length > 0;
                if (hasNew) {
                    dispatchNewAlerts(data.items, unreadCount, true);
                } else if (serverLatest > savedId) {
                    localStorage.setItem(storageLastKey, String(serverLatest));
                }

                refreshOpenNotificationsPage(unreadCount, hasNew);
                lastUnreadCount = unreadCount;
            })
            .catch(function () {})
            .finally(function () {
                isPolling = false;
            });
    }

    // Configure FilePond client-side JPEG compression (~80% quality) & Bangla error labels
    document.addEventListener('FilePond:init', function (event) {
        var pond = event && event.detail && event.detail.pond;
        if (!pond || typeof pond.setOptions !== 'function') {
            return;
        }
        pond.setOptions({
            imageTransformOutputQuality: 80,
            imageTransformOutputMimeType: 'image/jpeg',
            labelMaxFileSizeExceeded: 'ছবিটি অনেক বড়, আবার চেষ্টা করুন',
            labelFileProcessingError: 'ছবিটি অনেক বড়, আবার চেষ্টা করুন',
        });
    });

    var hiddenSince = document.visibilityState === 'hidden' ? Date.now() : null;
    var MAX_HIDDEN_POLL_MS = 5 * 60 * 1000; // Stop polling after tab is hidden for 5 minutes

    var initialUnread = Number(root.getAttribute('data-initial-unread') || 0);
    lastUnreadCount = initialUnread;
    syncSidebarBadge(initialUnread);
    updatePermissionBanner();

    // Delay first live poll by 30s so page load stays fast with 0 extra XHR on arrival
    lastPollAt = Date.now();

    pollTimer = setInterval(function () {
        var nowMs = Date.now();
        var isVisible = document.visibilityState === 'visible';

        if (!isVisible) {
            if (hiddenSince === null) {
                hiddenSince = nowMs;
            }
            if (nowMs - hiddenSince >= MAX_HIDDEN_POLL_MS) {
                return;
            }
        } else {
            hiddenSince = null;
        }

        var intervalMs = isVisible ? 30000 : 60000;
        if (nowMs - lastPollAt >= intervalMs - 250) {
            pollNotifications();
        }
    }, 10000);

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            hiddenSince = null;
            if (Date.now() - lastPollAt >= 15000) {
                pollNotifications();
            }
        } else {
            hiddenSince = Date.now();
        }
    });

    window.addEventListener('focus', function () {
        hiddenSince = null;
        if (Date.now() - lastPollAt >= 15000) {
            pollNotifications();
        }
    });
})();
