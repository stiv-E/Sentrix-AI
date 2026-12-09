(function () {
    const root = document.documentElement;
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const themeToggle = document.getElementById('themeToggle');
    const notificationButton = document.getElementById('notificationButton');
    const notificationPanel = document.getElementById('notificationPanel');
    const profileButton = document.getElementById('profileMenuButton');
    const profilePanel = document.getElementById('profilePanel');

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
