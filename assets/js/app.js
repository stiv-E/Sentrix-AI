(function () {
    const root = document.documentElement;
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const themeToggle = document.getElementById('themeToggle');
    const notificationButton = document.getElementById('notificationButton');
    const notificationPanel = document.getElementById('notificationPanel');
    const notificationCount = document.getElementById('notificationCount');
    const notificationList = document.getElementById('notificationList');
    const liveAlertToast = document.getElementById('liveAlertToast');
    const liveAlertIndicator = document.getElementById('liveAlertIndicator');
    const liveAlertTitle = document.getElementById('liveAlertTitle');
    const liveAlertMessage = document.getElementById('liveAlertMessage');
    const profileButton = document.getElementById('profileMenuButton');
    const profilePanel = document.getElementById('profilePanel');
    const deviceRegistrationButton = document.getElementById('deviceRegistrationToggle');
    const deviceRegistrationPanel = document.getElementById('deviceRegistration');
    let liveAlertTimer;

    deviceRegistrationButton?.addEventListener('click', () => {
        const open = deviceRegistrationButton.getAttribute('aria-expanded') === 'true';
        deviceRegistrationPanel.hidden = open;
        deviceRegistrationButton.setAttribute('aria-expanded', open ? 'false' : 'true');
        deviceRegistrationButton.textContent = open ? 'Add device' : 'Cancel';
        if (!open) deviceRegistrationPanel.querySelector('input:not([type="hidden"])')?.focus();
    });

    const savedTheme = localStorage.getItem('sentrix-theme');
    if (savedTheme) root.dataset.theme = savedTheme;

    themeToggle?.addEventListener('click', () => {
        const next = root.dataset.theme === 'light' ? 'dark' : 'light';
        root.dataset.theme = next;
        localStorage.setItem('sentrix-theme', next);
        themeToggle.setAttribute('aria-label', next === 'light' ? 'Switch to dark theme' : 'Switch to light theme');
    });

    document.getElementById('sidebarCollapse')?.addEventListener('click', () => {
        document.body.classList.toggle('sidebar-collapsed');
    });

    document.getElementById('mobileMenu')?.addEventListener('click', () => {
        sidebar.classList.add('open');
        overlay.classList.add('show');
    });

    overlay?.addEventListener('click', () => {
        sidebar.classList.remove('open');
        overlay.classList.remove('show');
    });

    function togglePanel(button, panel) {
        const open = panel.getAttribute('aria-hidden') === 'false';
        document.querySelectorAll('.dropdown').forEach((item) => item.setAttribute('aria-hidden', 'true'));
        panel.setAttribute('aria-hidden', open ? 'true' : 'false');
        button.setAttribute('aria-expanded', open ? 'false' : 'true');
    }

    notificationButton?.addEventListener('click', (event) => {
        event.stopPropagation();
        togglePanel(notificationButton, notificationPanel);
    });

    document.getElementById('liveAlertClose')?.addEventListener('click', () => {
        liveAlertToast.hidden = true;
        window.clearTimeout(liveAlertTimer);
    });

    function renderNotifications(notifications, unreadCount) {
        notificationCount.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
        notificationCount.hidden = unreadCount === 0;
        notificationButton.setAttribute(
            'aria-label',
            unreadCount === 0 ? 'Notifications' : `Notifications, ${unreadCount} unread`
        );
        notificationList.replaceChildren();

        if (notifications.length === 0) {
            const emptyState = document.createElement('p');
            emptyState.className = 'empty-state';
            emptyState.textContent = 'No unread alerts.';
            notificationList.append(emptyState);
            return;
        }

        notifications.forEach((alert) => {
            const link = document.createElement('a');
            link.className = 'notification-row unread';
            link.href = '?page=alerts';

            const dot = document.createElement('span');
            dot.className = `severity-dot ${alert.severity}`;
            const copy = document.createElement('span');
            const title = document.createElement('strong');
            title.textContent = alert.title;
            const details = document.createElement('small');
            details.textContent = `${alert.property_name} · ${alert.created_at}`;

            copy.append(title, details);
            link.append(dot, copy);
            notificationList.append(link);
        });
    }

    function showLiveAlert(alert, additionalCount) {
        const isUnknownFace = alert.event_type === 'unknown_face';
        liveAlertTitle.textContent = isUnknownFace ? 'Unrecognized face detected' : alert.title;
        liveAlertMessage.textContent = isUnknownFace
            ? `${alert.property_name}: Verify this event in Alerts.`
            : `${alert.property_name}: ${alert.title}`;
        if (additionalCount > 0) {
            liveAlertMessage.textContent += ` ${additionalCount} more new alert${additionalCount === 1 ? '' : 's'}.`;
        }
        liveAlertIndicator.className = `live-alert-indicator ${alert.severity}`;
        liveAlertToast.classList.toggle('high-priority', ['high', 'critical'].includes(alert.severity));
        liveAlertToast.hidden = false;
        window.clearTimeout(liveAlertTimer);
        liveAlertTimer = window.setTimeout(() => {
            liveAlertToast.hidden = true;
        }, 15000);
    }

    if (notificationButton && notificationList && liveAlertToast) {
        let lastAlertId = Number(notificationButton.dataset.lastAlertId) || 0;
        let pollInProgress = false;
        let pollFailureReported = false;

        const pollNotifications = async () => {
            if (pollInProgress || document.hidden) return;
            pollInProgress = true;
            try {
                const response = await fetch(`api/notifications.php?after=${encodeURIComponent(lastAlertId)}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                if (!response.ok) throw new Error(`Notification request failed with HTTP ${response.status}`);
                const data = await response.json();
                if (!data.success || !Array.isArray(data.notifications) || !Array.isArray(data.new_alerts)) {
                    throw new Error('Notification response had an unexpected format');
                }

                renderNotifications(data.notifications, Number(data.unread_count) || 0);
                const newAlerts = data.new_alerts;
                if (newAlerts.length > 0) {
                    showLiveAlert(newAlerts[0], newAlerts.length - 1);
                }
                lastAlertId = Math.max(lastAlertId, Number(data.latest_id) || 0);
                notificationButton.dataset.lastAlertId = String(lastAlertId);
                pollFailureReported = false;
            } catch (error) {
                if (!pollFailureReported) {
                    console.warn('SENTRIX live notifications could not be refreshed:', error);
                    pollFailureReported = true;
                }
            } finally {
                pollInProgress = false;
            }
        };

        pollNotifications();
        window.setInterval(pollNotifications, 7000);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) pollNotifications();
        });
    }

    profileButton?.addEventListener('click', (event) => {
        event.stopPropagation();
        togglePanel(profileButton, profilePanel);
    });

    document.addEventListener('click', (event) => {
        if (!event.target.closest('.dropdown')) {
            document.querySelectorAll('.dropdown').forEach((item) => item.setAttribute('aria-hidden', 'true'));
            notificationButton?.setAttribute('aria-expanded', 'false');
            profileButton?.setAttribute('aria-expanded', 'false');
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            document.querySelectorAll('.dropdown').forEach((item) => item.setAttribute('aria-hidden', 'true'));
            notificationButton?.setAttribute('aria-expanded', 'false');
            profileButton?.setAttribute('aria-expanded', 'false');
        }
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.matches('#aiUploadForm, [data-analyst-chat-form]')) return;
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }

        const button = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
        if (!button || button.disabled) return;
        form.dataset.submitting = 'true';
        button.disabled = true;
        button.classList.add('is-loading');
        button.setAttribute('aria-busy', 'true');
    }, true);
})();
