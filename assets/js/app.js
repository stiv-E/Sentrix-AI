(function () {
    const root = document.documentElement;
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    const themeToggle = document.getElementById('themeToggle');
    const notificationButton = document.getElementById('notificationButton');
    const notificationPanel = document.getElementById('notificationPanel');
    const profileButton = document.getElementById('profileMenuButton');
    const profilePanel = document.getElementById('profilePanel');
    const toastRegion = document.getElementById('toastRegion');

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
        if (button) button.setAttribute('aria-expanded', open ? 'false' : 'true');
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
        }
    });

    document.getElementById('markReadButton')?.addEventListener('click', () => {
        document.querySelectorAll('.notification-row').forEach((row) => row.classList.remove('unread'));
        document.querySelector('.notification-count')?.remove();
        showToast('Notifications marked as read');
    });

    document.querySelectorAll('[data-toast]').forEach((button) => {
        button.addEventListener('click', () => showToast(button.dataset.toast));
    });

    document.querySelectorAll('[data-modal]').forEach((button) => {
        button.addEventListener('click', () => openModal(button.dataset.modal));
    });

    function openModal(title) {
        const existing = document.querySelector('.modal-backdrop');
        if (existing) existing.remove();

        const backdrop = document.createElement('div');
        backdrop.className = 'modal-backdrop';
        backdrop.innerHTML = `
            <div class="modal" role="dialog" aria-modal="true" aria-label="${title}">
                <div class="modal-header"><div><span class="eyebrow">SENTRIX AI</span><h2>${title}</h2></div><button class="icon-button modal-close" type="button" aria-label="Close">×</button></div>
                <div class="modal-body">
                    <label class="field"><span>Name</span><input type="text" placeholder="Enter a name"></label>
                    <label class="field"><span>Property</span><select><option>Select property</option><option>Harbor Residence</option><option>Central Office</option></select></label>
                    <label class="field"><span>Notes</span><textarea rows="3" placeholder="Optional details"></textarea></label>
                </div>
                <div class="modal-footer"><button class="button secondary modal-close-action" type="button">Cancel</button><button class="button primary modal-save" type="button">Save</button></div>
            </div>`;
        document.body.appendChild(backdrop);
        requestAnimationFrame(() => backdrop.classList.add('show'));
        backdrop.querySelectorAll('.modal-close,.modal-close-action').forEach((button) => button.addEventListener('click', () => closeModal(backdrop)));
        backdrop.querySelector('.modal-save')?.addEventListener('click', () => {
            closeModal(backdrop);
            showToast(`${title} saved`);
        });
    }

    function closeModal(backdrop) {
        backdrop.classList.remove('show');
        setTimeout(() => backdrop.remove(), 180);
    }

    function showToast(message) {
        const toast = document.createElement('div');
        toast.className = 'toast';
        toast.innerHTML = `<span class="toast-icon">✓</span><span>${message}</span>`;
        toastRegion.appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('show'));
        setTimeout(() => {
            toast.classList.remove('show');
            setTimeout(() => toast.remove(), 180);
        }, 3200);
    }

    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventEvent?.();
            event.preventDefault();
            document.getElementById('globalSearch')?.focus();
        }
        if (event.key === 'Escape') {
            document.querySelectorAll('.dropdown').forEach((item) => item.setAttribute('aria-hidden', 'true'));
            document.querySelector('.modal-backdrop')?.remove();
        }
    });

    document.querySelectorAll('.segmented-control button').forEach((button) => {
        button.addEventListener('click', () => {
            button.parentElement.querySelectorAll('button').forEach((item) => item.classList.remove('active'));
            button.classList.add('active');
        });
    });
})();
