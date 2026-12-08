<?php
$page = isset($_GET['page']) ? preg_replace('/[^a-z-]/', '', strtolower($_GET['page'])) : 'overview';
$demoMode = isset($_GET['demo']) && $_GET['demo'] === '1';
$databaseStatus = null;

require_once __DIR__.'/config/database.php';

if (!$demoMode) {
    try {
        sentrixDatabase();
        $databaseStatus = 'connected';
    } catch (Throwable $exception) {
        $databaseStatus = 'unavailable';
    }
}

$navItems = [
    'overview' => ['Overview', 'grid'],
    'monitoring' => ['Live Monitoring', 'video'],
    'properties' => ['Properties', 'building'],
    'cameras' => ['Cameras & Devices', 'camera'],
    'intelligence' => ['AI Intelligence', 'sparkles'],
    'events' => ['Security Events', 'shield'],
    'alerts' => ['Alerts', 'bell'],
    'reports' => ['Reports', 'chart'],
    'team' => ['Team & Users', 'users'],
    'settings' => ['Settings', 'settings'],
];

$allowedPages = array_keys($navItems);
if (!in_array($page, $allowedPages, true)) {
    $page = 'overview';
}

$icons = [
    'grid' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
    'video' => '<rect x="3" y="6" width="13" height="12" rx="2"/><path d="m16 10 5-3v10l-5-3z"/>',
    'building' => '<path d="M3 21h18M6 21V5l6-2 6 2v16M9 9h.01M15 9h.01M9 13h.01M15 13h.01M9 17h.01M15 17h.01"/>',
    'camera' => '<path d="M14.5 4 16 7h3a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h3l1.5-3z"/><circle cx="12" cy="13" r="3"/>',
    'sparkles' => '<path d="m12 3-1.2 3.8L7 8l3.8 1.2L12 13l1.2-3.8L17 8l-3.8-1.2z"/><path d="m5 14-.7 2.3L2 17l2.3.7L5 20l.7-2.3L8 17l-2.3-.7z"/><path d="m19 13-.7 2.3L16 16l2.3.7L19 19l.7-2.3L22 16l-2.3-.7z"/>',
    'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
    'bell' => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
    'chart' => '<path d="M3 3v18h18M7 16l4-5 3 3 5-7"/>',
    'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>',
    'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06-1.42 1.42-.06-.06a1.7 1.7 0 0 0-1.88-.34 1.7 1.7 0 0 0-1.04 1.56V20h-2v-.48A1.7 1.7 0 0 0 12.34 18a1.7 1.7 0 0 0-1.88.34l-.06.06-1.42-1.42.06-.06A1.7 1.7 0 0 0 9.38 15a1.7 1.7 0 0 0-1.56-1.04H7.3v-2h.52A1.7 1.7 0 0 0 9.38 10a1.7 1.7 0 0 0-.34-1.88l-.06-.06L10.4 6.64l.06.06A1.7 1.7 0 0 0 12.34 7a1.7 1.7 0 0 0 1.04-1.56V5h2v.44A1.7 1.7 0 0 0 16.44 7a1.7 1.7 0 0 0 1.88-.34l.06-.06 1.42 1.42-.06.06A1.7 1.7 0 0 0 19.4 10a1.7 1.7 0 0 0 1.56 1.04H21.5v2h-.54A1.7 1.7 0 0 0 19.4 15z"/>',
    'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
    'menu' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
    'chevron' => '<path d="m9 18 6-6-6-6"/>',
    'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.65 17.65l1.42 1.42M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.65 6.35l1.42-1.42"/>',
    'moon' => '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>',
];

function icon($name, $size = 20) {
    global $icons;
    $path = $icons[$name] ?? '';
    return '<svg class="icon" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$path.'</svg>';
}

$pageTitle = $navItems[$page][0];
$demo = $demoMode;
?>
<!doctype html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#08111f">
    <title><?php echo htmlspecialchars($pageTitle); ?> — SENTRIX AI</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
    <div class="app-shell">
        <aside class="sidebar" id="sidebar" aria-label="Primary navigation">
            <div class="brand">
                <div class="brand-mark" aria-hidden="true">
                    <span></span><span></span><span></span>
                </div>
                <div class="brand-copy">
                    <strong>SENTRIX</strong>
                    <span>AI</span>
                </div>
                <button class="icon-button sidebar-collapse" id="sidebarCollapse" type="button" aria-label="Collapse sidebar">
                    <?= icon('chevron', 17) ?>
                </button>
            </div>

            <nav class="sidebar-nav">
                <?php foreach ($navItems as $key => [$label, $iconName]): ?>
                    <a class="nav-item <?= $key === $page ? 'active' : '' ?>" href="?page=<?= urlencode($key) ?><?= $demo ? '&amp;demo=1' : '' ?>" aria-current="<?= $key === $page ? 'page' : 'false' ?>">
                        <?= icon($iconName, 19) ?>
                        <span><?= htmlspecialchars($label) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="sidebar-footer">
                <button class="profile-card" type="button" id="profileMenuButton" aria-expanded="false">
                    <span class="avatar">AR</span>
                    <span class="profile-copy">
                        <strong>Alex Rivera</strong>
                        <small>Operations admin</small>
                    </span>
                    <?= icon('chevron', 16) ?>
                </button>
            </div>
        </aside>

        <div class="sidebar-overlay" id="sidebarOverlay"></div>

        <main class="main-shell">
            <header class="topbar">
                <div class="topbar-left">
                    <button class="icon-button mobile-menu" id="mobileMenu" type="button" aria-label="Open navigation">
                        <?= icon('menu', 20) ?>
                    </button>
                    <div class="page-context">
                        <span>Security Operations</span>
                        <strong><?= htmlspecialchars($pageTitle) ?></strong>
                    </div>
                </div>

                <div class="topbar-actions">
                    <label class="global-search">
                        <?= icon('search', 17) ?>
                        <input type="search" id="globalSearch" placeholder="Search properties, cameras..." aria-label="Search">
                        <kbd>⌘ K</kbd>
                    </label>
                    <div class="system-status" title="Monitoring services">
                        <span class="status-dot <?= $demoMode ? '' : ($databaseStatus === 'connected' ? '' : 'offline') ?>"></span>
                        <span><?= $demoMode ? 'Demonstration environment' : ($databaseStatus === 'connected' ? 'Database connected' : 'Database unavailable') ?></span>
                    </div>
                    <button class="icon-button theme-toggle" id="themeToggle" type="button" aria-label="Switch to light theme">
                        <span class="theme-icon-dark"><?= icon('moon', 18) ?></span>
                        <span class="theme-icon-light"><?= icon('sun', 18) ?></span>
                    </button>
                    <button class="icon-button notification-button" id="notificationButton" type="button" aria-label="Notifications">
                        <?= icon('bell', 19) ?>
                        <span class="notification-count">3</span>
                    </button>
                </div>
            </header>

            <?php if ($demo): ?>
                <div class="demo-banner" role="status">
                    <span class="demo-badge">Demo mode</span>
                    <span>Illustrative interface data only — no live security activity is being monitored.</span>
                    <a href="?page=<?= urlencode($page) ?>">Exit demo</a>
                </div>
            <?php endif; ?>

            <section class="content" id="mainContent">
                <?php include __DIR__.'/pages/'.$page.'.php'; ?>
            </section>
        </main>
    </div>

    <div class="dropdown notification-panel" id="notificationPanel" aria-hidden="true">
        <div class="dropdown-heading">
            <strong>Notifications</strong>
            <button type="button" id="markReadButton">Mark all read</button>
        </div>
        <div class="notification-list">
            <button type="button" class="notification-row unread"><span class="severity-dot critical"></span><span><strong>Perimeter motion detected</strong><small>North Gate · 2 min ago</small></span></button>
            <button type="button" class="notification-row unread"><span class="severity-dot warning"></span><span><strong>Camera connection degraded</strong><small>Warehouse Cam 04 · 18 min ago</small></span></button>
            <button type="button" class="notification-row unread"><span class="severity-dot info"></span><span><strong>Analysis review complete</strong><small>Office Lobby · 41 min ago</small></span></button>
        </div>
    </div>

    <div class="dropdown profile-panel" id="profilePanel" aria-hidden="true">
        <button type="button">Profile settings</button>
        <button type="button">Account security</button>
        <hr>
        <button type="button">Sign out</button>
    </div>

    <div class="toast-region" id="toastRegion" aria-live="polite"></div>
    <script src="assets/js/app.js"></script>
</body>
</html>
