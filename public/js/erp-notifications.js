(function () {
    var root = document.getElementById('erp-live-alert-root');
    if (!root) {
        return;
    }

    var liveUrl = root.getAttribute('data-live-url');
    var userId = root.getAttribute('data-user-id') || '0';
    var logoUrl = root.getAttribute('data-logo-url') || '/images/logo-icon.png';
    var notifListUrl = root.getAttribute('data-notif-list-url') || '/erp/erp-notifications';
    var csrfToken = root.getAttribute('data-csrf-token') || '';
    var baseDocTitle = document.title.replace(/^\(\d+\+?\)\s*/, '');

    var soundEnabled = root.getAttribute('data-sound-enabled') !== '0';
    var vibrateEnabled = root.getAttribute('data-vibrate-enabled') !== '0';

    var storageLastKey = 'erp_notif_last_id_' + userId;
    var storagePromptDismissedKey = 'erp_notif_prompt_dismissed_' + userId;
    var storageSoundUnlockedKey = 'erp_notif_sound_unlocked_v1';

    var swRegistration = null;
    var isPolling = false;
    var pollTimer = null;
    var lastPollAt = 0;
    var lastUnreadCount = null;
    var lastSoundPlayedAt = 0;
    var SOUND_COOLDOWN_MS = 5000;
    var seenNotificationIds = {};
    var channel = ('BroadcastChannel' in window) ? new BroadcastChannel('erp_live_notifications_' + userId) : null;

    function safeStorageGet(key) {
        try {
            return window.localStorage.getItem(key);
        } catch (e) {
            return null;
        }
    }

    function safeStorageSet(key, val) {
        try {
            window.localStorage.setItem(key, String(val));
        } catch (e) {}
    }

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js', { scope: '/' })
            .then(function (reg) {
                swRegistration = reg;
            })
            .catch(function () {});
    }

    // Preload soft & important local audio files once (ogg with mp3 fallback)
    function createPreloadedAudio(oggUrl, mp3Url) {
        try {
            var audio = document.createElement('audio');
            audio.preload = 'auto';
            audio.playsInline = true;
            var canOgg = typeof audio.canPlayType === 'function' && audio.canPlayType('audio/ogg; codecs="vorbis"') !== '';
            audio.src = (canOgg && oggUrl) ? oggUrl : (mp3Url || oggUrl || '');
            audio.load();
            return audio;
        } catch (e) {
            return null;
        }
    }

    var softAudio = createPreloadedAudio(
        root.getAttribute('data-sound-soft-ogg'),
        root.getAttribute('data-sound-soft-mp3')
    );
    var importantAudio = createPreloadedAudio(
        root.getAttribute('data-sound-important-ogg'),
        root.getAttribute('data-sound-important-mp3')
    );

    var soundUnlocked = safeStorageGet(storageSoundUnlockedKey) === '1';
    var soundUnlockBar = document.getElementById('erp-sound-unlock-bar');

    function updateSoundUnlockBanner() {
        if (!soundUnlockBar) {
            return;
        }
        if (soundEnabled && !soundUnlocked) {
            soundUnlockBar.style.display = 'flex';
        } else {
            soundUnlockBar.style.display = 'none';
        }
    }

    var audioPrimedThisSession = false;
    var activePushSubscribed = false;

    function unlockAudioOnFirstGesture() {
        soundUnlocked = true;
        safeStorageSet(storageSoundUnlockedKey, '1');
        updateSoundUnlockBanner();

        if (audioPrimedThisSession) {
            return;
        }
        audioPrimedThisSession = true;

        // Prime both audio elements silently on first user gesture of EVERY page session
        [softAudio, importantAudio].forEach(function (audio) {
            if (!audio) {
                return;
            }
            try {
                audio.muted = true;
                var p = audio.play();
                if (p && typeof p.then === 'function') {
                    p.then(function () {
                        audio.pause();
                        audio.currentTime = 0;
                        audio.muted = false;
                    }).catch(function () {
                        audio.muted = false;
                        audioPrimedThisSession = false;
                    });
                } else {
                    audio.pause();
                    audio.currentTime = 0;
                    audio.muted = false;
                }
            } catch (e) {
                audio.muted = false;
                audioPrimedThisSession = false;
            }
        });
    }

    document.addEventListener('pointerdown', unlockAudioOnFirstGesture, { passive: true });
    document.addEventListener('touchstart', unlockAudioOnFirstGesture, { passive: true });
    document.addEventListener('keydown', unlockAudioOnFirstGesture, { passive: true });

    // Listen for live Sound / Vibration toggles from My Profile
    window.addEventListener('erp-notif-prefs-updated', function (ev) {
        var detail = (ev && ev.detail) ? ev.detail : {};
        if (Array.isArray(detail) && detail.length > 0) {
            detail = detail[0] || {};
        }
        if (typeof detail.sound === 'boolean') {
            soundEnabled = detail.sound;
            root.setAttribute('data-sound-enabled', soundEnabled ? '1' : '0');
            updateSoundUnlockBanner();
        }
        if (typeof detail.vibrate === 'boolean') {
            vibrateEnabled = detail.vibrate;
            root.setAttribute('data-vibrate-enabled', vibrateEnabled ? '1' : '0');
        }
    });

    function playNotificationSound(isImportant) {
        if (!soundEnabled || activePushSubscribed) {
            return;
        }
        var now = Date.now();
        if (now - lastSoundPlayedAt < SOUND_COOLDOWN_MS) {
            return;
        }
        lastSoundPlayedAt = now;

        var audio = isImportant ? (importantAudio || softAudio) : (softAudio || importantAudio);
        if (!audio) {
            return;
        }

        try {
            audio.muted = false;
            audio.currentTime = 0;
            var playPromise = audio.play();
            if (playPromise && typeof playPromise.catch === 'function') {
                playPromise.catch(function () {
                    // Browser blocked autoplay before gesture — surface unlock banner
                    soundUnlocked = false;
                    updateSoundUnlockBanner();
                });
            }
        } catch (e) {}
    }

    function vibrateDevice(isImportant) {
        if (!vibrateEnabled) {
            return;
        }
        if (!('vibrate' in navigator) || typeof navigator.vibrate !== 'function') {
            return;
        }
        try {
            navigator.vibrate(isImportant ? [150, 90, 180] : 150);
        } catch (e) {}
    }

    function showSystemNotification(item) {
        // Show OS/browser notification only when tab is in the background and permission is granted
        if (document.visibilityState === 'visible' && document.hasFocus()) {
            return;
        }
        if (!('Notification' in window) || Notification.permission !== 'granted') {
            return;
        }

        var options = {
            body: item.message || 'Tap to view details',
            icon: logoUrl,
            badge: logoUrl,
            tag: 'erp-notif-' + item.id,
            renotify: true,
            silent: !soundEnabled,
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

    function markNotificationRead(markReadUrl) {
        if (!markReadUrl) {
            return;
        }
        try {
            fetch(markReadUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            }).catch(function () {});
        } catch (e) {}
    }

    function buildTypeIconSvg(iconType) {
        var svgNS = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(svgNS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('aria-hidden', 'true');

        var path = document.createElementNS(svgNS, 'path');
        path.setAttribute('stroke-linecap', 'round');
        path.setAttribute('stroke-linejoin', 'round');

        if (iconType === 'reminder') {
            path.setAttribute('d', 'M12 6v6l4 2m6-2a10 10 0 1 1-20 0 10 10 0 0 1 20 0Z');
        } else if (iconType === 'alert') {
            path.setAttribute('d', 'M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z');
        } else if (iconType === 'order') {
            path.setAttribute('d', 'M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007Z');
        } else {
            path.setAttribute('d', 'M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75V9A6 6 0 0 0 6 9v.75a8.967 8.967 0 0 1-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 0 1-5.714 0m5.714 0a3 3 0 1 1-5.714 0');
        }

        svg.appendChild(path);
        return svg;
    }

    function attachSwipeDismiss(card, dismissFn) {
        var startX = 0;
        var startY = 0;
        var deltaX = 0;
        var deltaY = 0;
        var dragging = false;

        card.addEventListener('touchstart', function (ev) {
            if (!ev.touches || ev.touches.length !== 1) return;
            startX = ev.touches[0].clientX;
            startY = ev.touches[0].clientY;
            deltaX = 0;
            deltaY = 0;
            dragging = true;
            card.style.transition = 'none';
        }, { passive: true });

        card.addEventListener('touchmove', function (ev) {
            if (!dragging || !ev.touches || ev.touches.length !== 1) return;
            deltaX = ev.touches[0].clientX - startX;
            deltaY = ev.touches[0].clientY - startY;
            if (Math.abs(deltaX) > 10 || deltaY < -10) {
                var tx = Math.abs(deltaX) >= Math.abs(deltaY) ? deltaX : 0;
                var ty = deltaY < 0 && Math.abs(deltaY) > Math.abs(deltaX) ? deltaY : 0;
                card.style.transform = 'translate(' + tx + 'px, ' + ty + 'px)';
                card.style.opacity = String(Math.max(0.35, 1 - (Math.abs(tx) + Math.abs(ty)) / 180));
            }
        }, { passive: true });

        card.addEventListener('touchend', function () {
            if (!dragging) return;
            dragging = false;
            card.style.transition = '';
            if (Math.abs(deltaX) > 70 || deltaY < -42) {
                dismissFn();
            } else {
                card.style.transform = '';
                card.style.opacity = '';
            }
        }, { passive: true });
    }

    function showTopToast(item) {
        var stack = document.getElementById('erp-toast-stack');
        if (!stack) {
            stack = document.createElement('div');
            stack.id = 'erp-toast-stack';
            stack.className = 'erp-toast-stack';
            document.body.appendChild(stack);
        }

        var iconType = item.icon_type || (item.is_important ? 'alert' : 'info');
        var card = document.createElement('div');
        card.className = 'erp-toast-card' + (item.is_important ? ' is-important' : '');
        card.setAttribute('role', 'alert');

        var link = document.createElement('a');
        link.href = item.url || notifListUrl;
        link.className = 'erp-toast-link';
        link.addEventListener('click', function (ev) {
            if (item.mark_read_url) {
                markNotificationRead(item.mark_read_url);
            }
            if ((item.entity_type || '').toLowerCase() === 'deploy') {
                ev.preventDefault();
                applyAppUpdate('/erp');
            }
        });

        var iconWrap = document.createElement('div');
        iconWrap.className = 'erp-toast-icon is-' + iconType;
        iconWrap.appendChild(buildTypeIconSvg(iconType));

        var body = document.createElement('div');
        body.className = 'erp-toast-body';

        var header = document.createElement('div');
        header.className = 'erp-toast-header';

        var titleEl = document.createElement('span');
        titleEl.className = 'erp-toast-title';
        titleEl.textContent = item.title || 'New Notification';

        var timeEl = document.createElement('span');
        timeEl.className = 'erp-toast-time';
        timeEl.textContent = item.time_dhaka || 'Now';

        header.appendChild(titleEl);
        header.appendChild(timeEl);

        var msgEl = document.createElement('div');
        msgEl.className = 'erp-toast-message';
        msgEl.textContent = item.message || '';

        body.appendChild(header);
        body.appendChild(msgEl);

        link.appendChild(iconWrap);
        link.appendChild(body);

        var dismissTimer = null;
        function dismissCard() {
            if (dismissTimer) {
                clearTimeout(dismissTimer);
                dismissTimer = null;
            }
            if (!card.parentNode) return;
            card.classList.add('is-leaving');
            setTimeout(function () {
                if (card.parentNode) {
                    card.remove();
                }
            }, 220);
        }

        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'erp-toast-close';
        closeBtn.setAttribute('aria-label', 'Dismiss alert');
        closeBtn.textContent = '×';
        closeBtn.addEventListener('click', function (ev) {
            ev.preventDefault();
            ev.stopPropagation();
            dismissCard();
        });

        card.appendChild(link);
        card.appendChild(closeBtn);
        attachSwipeDismiss(card, dismissCard);

        // Keep stack clean (max 2 visible toasts)
        while (stack.children.length >= 2) {
            stack.lastElementChild.remove();
        }
        stack.prepend(card);

        dismissTimer = setTimeout(dismissCard, 5000);
    }

    function updatePermissionBanner() {
        var promptEl = document.getElementById('erp-notif-permission-bar');
        if (!promptEl) {
            return;
        }

        if (!('Notification' in window) || Notification.permission !== 'default' || safeStorageGet(storagePromptDismissedKey) === '1') {
            promptEl.style.display = 'none';
            return;
        }

        promptEl.style.display = 'flex';
    }

    var enableBtn = document.getElementById('erp-enable-alerts-btn');
    if (enableBtn) {
        enableBtn.addEventListener('click', function () {
            unlockAudioOnFirstGesture();
            if ('Notification' in window && Notification.permission === 'default') {
                Notification.requestPermission().then(function (perm) {
                    updatePermissionBanner();
                    if (perm === 'granted') {
                        playNotificationSound(false);
                        showTopToast({
                            id: 'enabled',
                            title: 'Browser alerts enabled',
                            message: 'You will receive alerts for new notifications.',
                            icon_type: 'info',
                            url: notifListUrl,
                            time_dhaka: 'Now',
                        });
                    }
                }).catch(function () {
                    updatePermissionBanner();
                });
            } else {
                updatePermissionBanner();
            }
        });
    }

    var dismissBtn = document.getElementById('erp-dismiss-alerts-btn');
    if (dismissBtn) {
        dismissBtn.addEventListener('click', function () {
            safeStorageSet(storagePromptDismissedKey, '1');
            updatePermissionBanner();
        });
    }

    function triggerBadgePop(el) {
        if (!el) return;
        el.classList.remove('is-popping');
        void el.offsetWidth;
        el.classList.add('is-popping');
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

    function syncSidebarBadge(unreadCount, shouldPop) {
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
                if (shouldPop) {
                    triggerBadgePop(badge);
                }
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
                if (shouldPop) {
                    triggerBadgePop(mobileMenuBadge);
                }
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

        var maxId = Number(safeStorageGet(storageLastKey) || 0);
        var freshItems = [];

        items.forEach(function (item) {
            var id = Number(item.id || 0);
            if (id <= 0 || seenNotificationIds[id]) {
                return;
            }
            seenNotificationIds[id] = true;
            if (id > maxId) {
                maxId = id;
            }
            freshItems.push(item);
        });

        if (!freshItems.length) {
            return;
        }

        safeStorageSet(storageLastKey, String(maxId));

        var hasImportant = freshItems.some(function (it) {
            return Boolean(it.is_important);
        });

        // Batch toast: 1 summary toast if multiple arrived together, else the single item toast
        if (freshItems.length > 1) {
            var latest = freshItems[freshItems.length - 1];
            showTopToast({
                id: 'batch-' + maxId,
                title: freshItems.length + ' new notifications',
                message: (latest.title || 'New activity') + ' — tap to view all',
                icon_type: hasImportant ? 'alert' : 'info',
                is_important: hasImportant,
                url: notifListUrl,
                time_dhaka: latest.time_dhaka || 'Now',
            });
            showSystemNotification({
                id: 'batch-' + maxId,
                title: freshItems.length + ' new notifications',
                message: latest.title || 'Tap to view notifications',
                url: notifListUrl,
            });
        } else {
            showTopToast(freshItems[0]);
            showSystemNotification(freshItems[0]);
        }

        playNotificationSound(hasImportant);
        vibrateDevice(hasImportant);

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
                    var current = Number(safeStorageGet(storageLastKey) || 0);
                    if (Number(ev.data.latestId) > current) {
                        safeStorageSet(storageLastKey, String(ev.data.latestId));
                    }
                }
                if (typeof ev.data.unreadCount !== 'undefined') {
                    var nextCount = Number(ev.data.unreadCount);
                    var changed = lastUnreadCount !== null && nextCount > lastUnreadCount;
                    syncSidebarBadge(nextCount, changed);
                    refreshOpenNotificationsPage(nextCount, false);
                    lastUnreadCount = nextCount;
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

        var rawSaved = safeStorageGet(storageLastKey);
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
                var countIncreased = lastUnreadCount !== null && unreadCount > lastUnreadCount;

                syncSidebarBadge(unreadCount, countIncreased);

                if (isFirstSync || serverLatest < savedId) {
                    safeStorageSet(storageLastKey, String(serverLatest));
                    if (Array.isArray(data.pending_internal_notes) && data.pending_internal_notes.length > 0) {
                        enqueueInternalNotePopups(data.pending_internal_notes);
                    }
                    refreshOpenNotificationsPage(unreadCount, false);
                    lastUnreadCount = unreadCount;
                    return;
                }

                var hasNew = Array.isArray(data.items) && data.items.length > 0;
                if (hasNew) {
                    dispatchNewAlerts(data.items, unreadCount, true);
                } else if (serverLatest > savedId) {
                    safeStorageSet(storageLastKey, String(serverLatest));
                }

                if (Array.isArray(data.pending_internal_notes) && data.pending_internal_notes.length > 0) {
                    enqueueInternalNotePopups(data.pending_internal_notes);
                }

                refreshOpenNotificationsPage(unreadCount, hasNew);
                lastUnreadCount = unreadCount;
            })
            .catch(function () {})
            .finally(function () {
                isPolling = false;
            });
    }

    // Batch O: "Important internal note" non-focus-stealing popup queue (one at a time, stays until user acts)
    var notePopupQueue = [];
    var notePopupActive = null;
    var notePopupSeenIds = {};
    var notePopupEl = null;

    function enqueueInternalNotePopups(list) {
        var added = false;
        list.forEach(function (item) {
            if (!item || !item.note_id || notePopupSeenIds[item.note_id]) {
                return;
            }
            notePopupSeenIds[item.note_id] = true;
            notePopupQueue.push(item);
            added = true;
        });

        if (added && !notePopupActive) {
            playNotificationSound(true);
            try {
                if (vibrateEnabled && navigator.vibrate) {
                    navigator.vibrate([160, 80, 160]);
                }
            } catch (e) {}
            showNextInternalNotePopup();
        }
    }

    function ackInternalNotePopup(note, redirectUrl) {
        if (!note || !note.ack_url) {
            if (redirectUrl) window.location.href = redirectUrl;
            return;
        }
        fetch(note.ack_url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken
            }
        }).finally(function () {
            if (redirectUrl) {
                window.location.href = redirectUrl;
                return;
            }
            notePopupActive = null;
            if (notePopupEl && notePopupEl.parentNode) {
                notePopupEl.parentNode.removeChild(notePopupEl);
            }
            notePopupEl = null;
            showNextInternalNotePopup();
        });
    }

    function showNextInternalNotePopup() {
        if (notePopupActive || notePopupQueue.length === 0) {
            return;
        }
        var note = notePopupQueue.shift();
        notePopupActive = note;

        var wrap = document.createElement('div');
        wrap.className = 'erp-inote-popup-card';
        wrap.setAttribute('role', 'status');
        wrap.setAttribute('aria-live', 'polite');

        var header = document.createElement('div');
        header.className = 'erp-inote-popup-head';
        header.innerHTML = '<strong>Important internal note</strong><span>' + (note.invoice_no || '') + '</span>';
        wrap.appendChild(header);

        var meta = document.createElement('div');
        meta.className = 'erp-inote-popup-meta';
        meta.textContent = (note.sender_name || 'Staff') + ' (' + (note.sender_role || 'Staff') + ') · ' + (note.time_dhaka || '');
        wrap.appendChild(meta);

        if (note.body) {
            var body = document.createElement('p');
            body.className = 'erp-inote-popup-body';
            body.textContent = note.body;
            wrap.appendChild(body);
        }

        if (note.voice_url) {
            var audio = document.createElement('audio');
            audio.controls = true;
            audio.preload = 'metadata';
            audio.src = note.voice_url;
            audio.className = 'erp-voice-audio';
            wrap.appendChild(audio);
        }

        var actions = document.createElement('div');
        actions.className = 'erp-inote-popup-actions';

        var replyBtn = document.createElement('button');
        replyBtn.type = 'button';
        replyBtn.className = 'erp-inote-popup-btn is-primary';
        replyBtn.textContent = 'Reply';
        replyBtn.addEventListener('click', function () {
            ackInternalNotePopup(note, note.reply_url || note.order_url);
        });

        var openBtn = document.createElement('button');
        openBtn.type = 'button';
        openBtn.className = 'erp-inote-popup-btn';
        openBtn.textContent = 'Open order';
        openBtn.addEventListener('click', function () {
            ackInternalNotePopup(note, note.order_url);
        });

        var gotItBtn = document.createElement('button');
        gotItBtn.type = 'button';
        gotItBtn.className = 'erp-inote-popup-btn';
        gotItBtn.textContent = 'Got it';
        gotItBtn.addEventListener('click', function () {
            ackInternalNotePopup(note, null);
        });

        actions.appendChild(replyBtn);
        actions.appendChild(openBtn);
        actions.appendChild(gotItBtn);
        wrap.appendChild(actions);

        document.body.appendChild(wrap);
        notePopupEl = wrap;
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
    syncSidebarBadge(initialUnread, false);
    updatePermissionBanner();
    updateSoundUnlockBanner();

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

    // =========================================================================
    // Batch G + Batch S: Real Web Push Subscription Management (window.ErpPush)
    // =========================================================================
    var vapidPublicKey = (root.getAttribute('data-vapid-public-key') || '').trim();
    var pushStatusUrl = root.getAttribute('data-push-status-url') || '';
    var pushSubscribeUrl = root.getAttribute('data-push-subscribe-url') || '';
    var pushUnsubscribeUrl = root.getAttribute('data-push-unsubscribe-url') || '';
    var pushTestUrl = root.getAttribute('data-push-test-url') || '';
    var pushTestDelayedUrl = root.getAttribute('data-push-test-delayed-url') || '';
    var storageEndpointKey = 'erp_push_endpoint_' + userId;
    var lastPushError = '';

    function currentCsrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta && meta.getAttribute('content')) {
            return meta.getAttribute('content');
        }
        return csrfToken;
    }

    function urlBase64ToUint8Array(base64String) {
        var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);
        for (var i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    function subscriptionMatchesCurrentKey(sub) {
        if (!sub || !sub.options || !sub.options.applicationServerKey || !isPushConfigured()) {
            return true;
        }
        try {
            var existingBytes = new Uint8Array(sub.options.applicationServerKey);
            var expectedBytes = urlBase64ToUint8Array(vapidPublicKey);
            if (existingBytes.length !== expectedBytes.length) {
                return false;
            }
            for (var i = 0; i < existingBytes.length; i++) {
                if (existingBytes[i] !== expectedBytes[i]) {
                    return false;
                }
            }
            return true;
        } catch (e) {
            return false;
        }
    }

    function isPushSupported() {
        return ('serviceWorker' in navigator) && ('PushManager' in window) && ('Notification' in window);
    }

    function isPushConfigured() {
        return vapidPublicKey.length > 10;
    }

    function emitPushState(state, errorMessage) {
        activePushSubscribed = (state === 'on');
        if (typeof errorMessage === 'string') {
            lastPushError = errorMessage;
        } else if (state === 'on' || state === 'off') {
            lastPushError = '';
        }
        window.dispatchEvent(new CustomEvent('erp-push-state-changed', {
            detail: { state: state, error: lastPushError }
        }));
    }

    function checkServerSubscription(endpoint) {
        if (!pushStatusUrl || !endpoint) {
            return Promise.resolve({ ok: false, saved: false, message: 'Push status endpoint missing.' });
        }
        return fetch(pushStatusUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': currentCsrfToken()
            },
            body: JSON.stringify({ endpoint: endpoint })
        }).then(function (res) {
            if (res.status === 419) {
                return { ok: false, saved: false, status: 419, message: 'Session expired (419). Reload the page and tap Reconnect.' };
            }
            if (res.status === 401 || res.status === 403) {
                return { ok: false, saved: false, status: res.status, message: 'Please sign in again to connect notifications.' };
            }
            if (!res.ok) {
                return { ok: false, saved: false, status: res.status, message: 'Server error checking push status (HTTP ' + res.status + ').' };
            }
            return res.json().then(function (data) {
                return {
                    ok: true,
                    configured: !!data.configured,
                    saved: !!data.saved,
                    device_count: data.device_count || 0
                };
            });
        }).catch(function () {
            return { ok: false, saved: false, message: 'Network error checking server connection.' };
        });
    }

    function saveSubscriptionToServer(sub) {
        var json = sub.toJSON ? sub.toJSON() : {};
        var keys = json.keys || {};
        if (!sub.endpoint || !keys.p256dh || !keys.auth || !pushSubscribeUrl) {
            return Promise.resolve({ ok: false, message: 'Browser did not provide valid push keys.' });
        }

        return fetch(pushSubscribeUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': currentCsrfToken()
            },
            body: JSON.stringify({
                endpoint: sub.endpoint,
                previous_endpoint: safeStorageGet(storageEndpointKey) || null,
                keys: { p256dh: keys.p256dh, auth: keys.auth },
                content_encoding: (PushManager.supportedContentEncodings && PushManager.supportedContentEncodings[0]) || 'aes128gcm'
            })
        }).then(function (res) {
            if (res.ok) {
                safeStorageSet(storageEndpointKey, sub.endpoint);
                emitPushState('on', '');
                return { ok: true, state: 'on', message: '' };
            }
            if (res.status === 419) {
                var msg419 = 'Session expired (419). Reload the page and tap Reconnect.';
                emitPushState('not_connected', msg419);
                return { ok: false, state: 'not_connected', status: 419, message: msg419 };
            }
            if (res.status === 401 || res.status === 403) {
                var msgAuth = 'Please sign in again to save this device.';
                emitPushState('not_connected', msgAuth);
                return { ok: false, state: 'not_connected', status: res.status, message: msgAuth };
            }
            return res.json().catch(function () { return {}; }).then(function (data) {
                var msg = (data && data.message) ? data.message : ('Server could not save this device (HTTP ' + res.status + ').');
                emitPushState('not_connected', msg);
                return { ok: false, state: 'not_connected', status: res.status, message: msg };
            });
        }).catch(function () {
            var netMsg = 'Network error saving this device. Check internet and tap Reconnect.';
            emitPushState('not_connected', netMsg);
            return { ok: false, state: 'not_connected', message: netMsg };
        });
    }

    function ensureFreshSubscription(reg, forceResubscribe) {
        return reg.pushManager.getSubscription().then(function (existing) {
            var needsResub = forceResubscribe || !existing || !subscriptionMatchesCurrentKey(existing);
            if (!needsResub) {
                return existing;
            }
            var unsubPromise = existing ? existing.unsubscribe().catch(function () {}) : Promise.resolve();
            return unsubPromise.then(function () {
                return reg.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(vapidPublicKey)
                });
            });
        });
    }

    function getPushState() {
        if (!isPushConfigured()) {
            emitPushState('not_configured', '');
            return Promise.resolve('not_configured');
        }
        if (!isPushSupported()) {
            emitPushState('not_supported', '');
            return Promise.resolve('not_supported');
        }
        if (Notification.permission === 'denied') {
            emitPushState('blocked', '');
            return Promise.resolve('blocked');
        }
        if (Notification.permission !== 'granted') {
            emitPushState('off', '');
            return Promise.resolve('off');
        }

        return navigator.serviceWorker.ready.then(function (reg) {
            return reg.pushManager.getSubscription().then(function (sub) {
                if (!sub) {
                    emitPushState('off', '');
                    return 'off';
                }
                if (!subscriptionMatchesCurrentKey(sub)) {
                    // Key changed on server -> re-subscribe & save automatically
                    return subscribeNow(false, true).then(function (res) { return res.state; });
                }
                return checkServerSubscription(sub.endpoint).then(function (srv) {
                    if (srv.ok && srv.configured === false) {
                        emitPushState('not_configured', '');
                        return 'not_configured';
                    }
                    if (srv.ok && srv.saved) {
                        emitPushState('on', '');
                        return 'on';
                    }
                    // Not saved on server yet -> save automatically now
                    return saveSubscriptionToServer(sub).then(function (saveRes) {
                        return saveRes.state;
                    });
                });
            });
        }).catch(function () {
            emitPushState('not_connected', 'Could not check notification status on this device.');
            return 'not_connected';
        });
    }

    function subscribeNow(askPermission, forceResubscribe) {
        if (!isPushConfigured()) return Promise.resolve({ ok: false, state: 'not_configured', message: 'Push not configured' });
        if (!isPushSupported()) return Promise.resolve({ ok: false, state: 'not_supported', message: 'Not supported on this browser' });

        var permPromise = (Notification.permission === 'granted')
            ? Promise.resolve('granted')
            : (askPermission ? Notification.requestPermission() : Promise.resolve(Notification.permission));

        return permPromise.then(function (perm) {
            if (perm === 'denied') {
                emitPushState('blocked', '');
                return { ok: false, state: 'blocked', message: 'Notifications are blocked in phone settings.' };
            }
            if (perm !== 'granted') {
                emitPushState('off', '');
                return { ok: false, state: 'off', message: 'Notification permission was not granted.' };
            }

            return navigator.serviceWorker.ready.then(function (reg) {
                return ensureFreshSubscription(reg, !!forceResubscribe).then(function (sub) {
                    return saveSubscriptionToServer(sub);
                });
            });
        }).catch(function (err) {
            var msg = (err && err.message) ? ('Could not subscribe: ' + err.message) : 'Could not enable push notifications on this device.';
            emitPushState('not_connected', msg);
            return { ok: false, state: 'not_connected', message: msg };
        });
    }

    function unsubscribeCurrentDevice() {
        if (!isPushSupported()) return Promise.resolve();
        return navigator.serviceWorker.ready.then(function (reg) {
            return reg.pushManager.getSubscription();
        }).then(function (sub) {
            if (!sub) return;
            var ep = sub.endpoint;
            return fetch(pushUnsubscribeUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': currentCsrfToken()
                },
                body: JSON.stringify({ endpoint: ep })
            }).catch(function () {}).finally(function () {
                sub.unsubscribe().catch(function () {});
                emitPushState('off', '');
            });
        }).catch(function () {});
    }

    function sendPushTest(delayed) {
        var target = delayed ? pushTestDelayedUrl : pushTestUrl;
        if (!target) return Promise.resolve({ ok: false, message: 'Push endpoint unavailable' });

        var endpointPromise = isPushSupported()
            ? navigator.serviceWorker.ready.then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) { return sub ? sub.endpoint : ''; }).catch(function () { return ''; })
            : Promise.resolve('');

        return endpointPromise.then(function (endpoint) {
            return fetch(target, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': currentCsrfToken()
                },
                body: JSON.stringify({ endpoint: endpoint })
            }).then(function (res) {
                if (res.status === 419) {
                    return { ok: false, message: 'Session expired (419). Reload the page and tap Reconnect.' };
                }
                return res.json().catch(function () {
                    return { ok: false, message: 'Unexpected server response (HTTP ' + res.status + ').' };
                }).then(function (data) {
                    if (!data.ok && (data.code === 'NOT_SAVED' || data.code === 'NO_DEVICES' || data.expired)) {
                        emitPushState('not_connected', data.message || 'Device not connected on server.');
                    }
                    return data;
                });
            });
        }).catch(function () {
            return { ok: false, message: 'Network error sending test notification.' };
        });
    }

    window.ErpPush = {
        isSupported: isPushSupported,
        isConfigured: isPushConfigured,
        getState: getPushState,
        getLastError: function () { return lastPushError; },
        enable: function () { return subscribeNow(true, false); },
        reconnect: function () { return subscribeNow(true, true); },
        syncIfGranted: function () {
            if (isPushConfigured() && isPushSupported() && Notification.permission === 'granted') {
                return getPushState();
            }
            return getPushState();
        },
        unsubscribe: unsubscribeCurrentDevice,
        sendTest: function () { return sendPushTest(false); },
        sendTestDelayed: function () { return sendPushTest(true); }
    };

    // On every app open: silently re-subscribe if permission is granted and subscription is missing/changed
    window.ErpPush.syncIfGranted();

    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.addEventListener('message', function (ev) {
            if (ev && ev.data && ev.data.type === 'ERP_PUSH_RESUBSCRIBE') {
                window.ErpPush.syncIfGranted();
            }
        });
    }

    // Activate any waiting service worker and reload once without touching auth/session cookies.
    // Triggered ONLY when the user explicitly taps an "App updated" notification (never auto-reloads while filling forms).
    var appUpdateInFlight = false;
    function applyAppUpdate(targetUrl) {
        if (appUpdateInFlight) {
            return;
        }
        appUpdateInFlight = true;
        var destination = targetUrl || '/erp';

        var doReload = function () {
            try {
                window.location.replace(destination);
            } catch (e) {
                window.location.href = destination;
            }
        };

        if (!('serviceWorker' in navigator)) {
            doReload();
            return;
        }

        var reloaded = false;
        var reloadOnce = function () {
            if (reloaded) return;
            reloaded = true;
            doReload();
        };

        try {
            navigator.serviceWorker.addEventListener('controllerchange', reloadOnce, { once: true });
            navigator.serviceWorker.getRegistration().then(function (reg) {
                if (!reg) {
                    reloadOnce();
                    return;
                }
                return reg.update().catch(function () {}).then(function () {
                    if (reg.waiting) {
                        reg.waiting.postMessage({ type: 'SKIP_WAITING' });
                    }
                    setTimeout(reloadOnce, 600);
                });
            }).catch(reloadOnce);
        } catch (e) {
            reloadOnce();
        }
    }

    window.ErpApplyAppUpdate = applyAppUpdate;

    window.addEventListener('erp-apply-app-update', function (ev) {
        var detail = ev && ev.detail ? ev.detail : {};
        var url = Array.isArray(detail) ? (detail[0] && detail[0].url) : detail.url;
        applyAppUpdate(url || '/erp');
    });

    // When opened via a Web Push tap with ?erp_refresh=1, strip param and activate latest SW once
    try {
        var params = new URLSearchParams(window.location.search || '');
        if (params.get('erp_refresh') === '1') {
            params.delete('erp_refresh');
            var cleanUrl = window.location.pathname + (params.toString() ? '?' + params.toString() : '') + (window.location.hash || '');
            var refreshGuardKey = 'erp_sw_refreshed_' + window.location.pathname;
            if (!window.sessionStorage.getItem(refreshGuardKey)) {
                window.sessionStorage.setItem(refreshGuardKey, '1');
                applyAppUpdate(cleanUrl || '/erp');
            } else {
                window.sessionStorage.removeItem(refreshGuardKey);
                if (window.history && typeof window.history.replaceState === 'function') {
                    window.history.replaceState({}, '', cleanUrl || '/erp');
                }
            }
        }
    } catch (e) {}

    // Remove this device's push subscription when signing out
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (form && form.action && form.action.indexOf('/logout') !== -1) {
            unsubscribeCurrentDevice();
        }
    }, true);
})();
