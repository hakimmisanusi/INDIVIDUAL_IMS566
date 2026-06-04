<?php
session_start();

// 1. DATABASE SETUP & LIVE MIGRATION
$db = new PDO('sqlite:notes_reminders.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Core Architecture
$db->exec("CREATE TABLE IF NOT EXISTS items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    type TEXT CHECK(type IN ('note', 'reminder')),
    title TEXT NOT NULL,
    content TEXT,
    category TEXT DEFAULT 'Personal',
    reminder_date TEXT,
    is_completed INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

// SMART MIGRATION: Automatically add 'is_pinned' column if it doesn't exist yet
try {
    $db->exec("ALTER TABLE items ADD COLUMN is_pinned INTEGER DEFAULT 0");
} catch (PDOException $e) {
    // Column already exists, skip silently!
}

$auth_error = $_SESSION['auth_error'] ?? '';
unset($_SESSION['auth_error']); 
$isLoggedIn = isset($_SESSION['user_id']);

// 2. HANDLE SECURED POST ACTIONS
if ($isLoggedIn && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = $_SESSION['user_id'];

    // Handle Item Deletion
    if (isset($_POST['delete_id'])) {
        $stmt = $db->prepare("DELETE FROM items WHERE id = ? AND user_id = ?");
        $stmt->execute([$_POST['delete_id'], $userId]);
        header("Location: index.php"); exit;
    }
    
    // Handle Complete/Incomplete Toggle
    if (isset($_POST['toggle_id'])) {
        $stmt = $db->prepare("UPDATE items SET is_completed = 1 - is_completed WHERE id = ? AND user_id = ?");
        $stmt->execute([$_POST['toggle_id'], $userId]);
        header("Location: index.php"); exit;
    }

    // Handle Pin/Unpin Toggle
    if (isset($_POST['pin_id'])) {
        $stmt = $db->prepare("UPDATE items SET is_pinned = 1 - is_pinned WHERE id = ? AND user_id = ?");
        $stmt->execute([$_POST['pin_id'], $userId]);
        header("Location: index.php"); exit;
    }

    // Handle Creation
    if (isset($_POST['title'])) {
        $type = $_POST['type'] ?? 'note';
        $title = trim($_POST['title']);
        $content = trim($_POST['content'] ?? '');
        $category = $_POST['category'] ?? 'Personal';
        $reminder_date = $_POST['reminder_date'] ?? null;

        if (!empty($title)) {
            $stmt = $db->prepare("INSERT INTO items (user_id, type, title, content, category, reminder_date) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$userId, $type, $title, $content, $category, $type === 'reminder' ? $reminder_date : null]);
            header("Location: index.php"); exit;
        }
    }
}

// 3. STATISTICS, ALERTS & ENTRY FETCHING
$items = [];
$urgent_reminders = [];
$stats = ['notes' => 0, 'reminders' => 0, 'completed' => 0];
$filter = $_GET['filter'] ?? 'all';
$search = trim($_GET['search'] ?? '');

if ($isLoggedIn) {
    $userId = $_SESSION['user_id'];

    // Fetch Analytics Statistics
    $stmt = $db->prepare("SELECT type, is_completed, COUNT(*) as count FROM items WHERE user_id = ? GROUP BY type, is_completed");
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['type'] === 'note') $stats['notes'] += $row['count'];
        if ($row['type'] === 'reminder') {
            $stats['reminders'] += $row['count'];
            if ($row['is_completed'] == 1) $stats['completed'] += $row['count'];
        }
    }

    // Fetch Urgent/Upcoming Reminders (Due within next 24 hours, uncompleted)
    $current_time = date('Y-m-d H:i:s');
    $tomorrow_time = date('Y-m-d H:i:s', strtotime('+24 hours'));
    $stmt = $db->prepare("SELECT * FROM items WHERE user_id = ? AND type = 'reminder' AND is_completed = 0 AND reminder_date BETWEEN ? AND ? ORDER BY reminder_date ASC");
    $stmt->execute([$userId, $current_time, $tomorrow_time]);
    $urgent_reminders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch Main Feed Workspace Items (Prioritizing Pinned Items)
    $query = "SELECT * FROM items WHERE user_id = ?";
    $params = [$userId];

    if ($filter === 'notes') { $query .= " AND type = 'note'"; }
    if ($filter === 'reminders') { $query .= " AND type = 'reminder' AND is_completed = 0"; }
    if (!empty($search)) { 
        $query .= " AND (title LIKE ? OR content LIKE ?)"; 
        $params[] = "%$search%"; $params[] = "%$search%";
    }
    
    // Crucial Ordering Rule: Pinned items stay at the absolute top
    $query .= " ORDER BY is_pinned DESC, is_completed ASC, created_at DESC";

    $stmt = $db->prepare($query);
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getCategoryBadgeStyle($cat) {
    return match($cat) {
        'Work' => 'background-color: #4a148c; color: #e1bee7;',
        'Urgent' => 'background-color: #b71c1c; color: #ffcdd2;',
        'Idea' => 'background-color: #311b92; color: #d1c4e9;',
        default => 'background-color: #6a1b9a; color: #f3e5f5;',
    };
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MindSpace Pro Dashboard</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    
    <style>
        body { background-color: #0d0b14; color: #e0dced; font-family: 'Segoe UI', system-ui, sans-serif; }
        :root { --accent-purple: #9d4edd; --soft-purple-glow: rgba(157, 78, 221, 0.15); }
        .navbar { background-color: #07050a !important; border-bottom: 1px solid #241938; }
        .navbar-brand, .brand-icon { color: var(--accent-purple) !important; font-weight: 700; }
        
        .custom-card { background-color: #161224; border: 1px solid #2c2245; border-radius: 16px; transition: transform 0.25s, box-shadow 0.25s; }
        .custom-card:hover { transform: translateY(-3px); border-color: var(--accent-purple); box-shadow: 0 8px 24px var(--soft-purple-glow); }
        
        /* Pin Feature Styles */
        .pinned-card { border: 1px solid #9d4edd !important; background: linear-gradient(145deg, #161224, #1d1433); }
        .pin-btn { color: #8e82a6; transition: color 0.2s; }
        .pin-btn:hover, .pin-active { color: #ff9e00 !important; }

        /* Stats Cards Styles */
        .stat-box { border-left: 4px solid var(--accent-purple) !important; background-color: #130f1f; border-radius: 10px; }
        
        /* Urgent Pulsing Alert Alert Styles */
        .urgent-alert-banner {
            background: linear-gradient(90deg, #3a0ca3, #b71c1c);
            border: 1px solid #ff4d4d;
            border-radius: 12px;
            animation: pulseGlow 2s infinite alternate;
        }
        @keyframes pulseGlow {
            0% { box-shadow: 0 0 5px rgba(255, 77, 77, 0.2); }
            100% { box-shadow: 0 0 15px rgba(255, 77, 77, 0.5); }
        }

        .form-control, .form-select { background-color: #1f1a33; border: 1px solid #3d3266; color: #ffffff !important; }
        .form-control:focus, .form-select:focus { background-color: #1f1a33; border-color: var(--accent-purple); color: #ffffff !important; box-shadow: 0 0 0 0.25rem var(--soft-purple-glow); }
        .form-control::placeholder { color: #a59cb8 !important; opacity: 0.7; }
        .btn-purple { background-color: #7b2cbf; color: #ffffff; border: none; border-radius: 8px; }
        .btn-purple:hover { background-color: #9d4edd; color: #ffffff; box-shadow: 0 0 12px var(--soft-purple-glow); }
        .btn-outline-purple { color: var(--accent-purple); border: 1px solid var(--accent-purple); border-radius: 8px; }
        .btn-outline-purple:hover, .btn-check:checked + .btn-outline-purple { background-color: #7b2cbf; border-color: #7b2cbf; color: white; }
        .btn-filter { color: #b3a9cc; border: 1px solid #2c2245; }
        .btn-filter.active { background-color: #2c2245; color: var(--accent-purple); border-color: var(--accent-purple); }
        .completed-item { opacity: 0.4; text-decoration: line-through; }
        .text-purple-light { color: #c8b1e6; }
        .text-muted-custom { color: #8e82a6; }
        .auth-container { max-width: 400px; margin: 8% auto; }
    </style>
</head>
<body>

    <nav class="navbar navbar-expand-lg navbar-dark mb-5 shadow-sm">
        <div class="container">
            <a class="navbar-brand fs-4" href="index.php">
                <i class="bi bi-journal-check brand-icon me-2"></i>MindSpace
            </a>
            <?php if ($isLoggedIn): ?>
                <span class="navbar-text d-flex align-items-center gap-3">
                    <span class="text-purple-light"><i class="bi bi-person-circle me-1"></i><?= htmlspecialchars($_SESSION['username']) ?></span>
                    <a href="auth.php?logout=1" class="btn btn-sm btn-outline-danger py-1">Logout</a>
                </span>
            <?php endif; ?>
        </div>
    </nav>

    <div class="container">
        <?php if (!$isLoggedIn): ?>
            <div class="auth-container">
                <div class="card custom-card p-4 shadow">
                    <div class="text-center mb-4">
                        <h3 class="fw-bold text-white m-0" id="authTitle">Sign In</h3>
                        <p class="text-muted-custom small mt-1" id="authSubtitle">Access your private workspace environment.</p>
                    </div>
                    <?php if (!empty($auth_error)): ?>
                        <div class="alert alert-danger border-0 small py-2 text-center" style="background-color: #4a1525; color: #ffb3c6;"><?= htmlspecialchars($auth_error) ?></div>
                    <?php endif; ?>
                    <form action="auth.php" method="POST" id="authForm">
                        <input type="hidden" name="action" id="authAction" value="login">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-muted-custom">USERNAME</label>
                            <input type="text" name="username" class="form-control" required placeholder="Enter unique alias">
                        </div>
                        <div class="mb-4">
                            <label class="form-label small fw-bold text-muted-custom">PASSWORD</label>
                            <input type="password" name="password" class="form-control" required placeholder="••••••••">
                        </div>
                        <button type="submit" class="btn btn-purple w-100 py-2 fw-bold mb-3" id="authBtn">Enter Dashboard</button>
                        <div class="text-center small">
                            <a href="#" class="text-purple-light text-decoration-none" id="toggleAuthMode" onclick="switchAuthMode(event)">New here? Create private account</a>
                        </div>
                    </form>
                </div>
            </div>

        <?php else: ?>
            
            <div class="row mb-5">
                <div class="col-md-4 mb-3 mb-md-0">
                    <div class="card custom-card stat-box p-3 shadow-sm d-flex flex-row align-items-center justify-content-between">
                        <div>
                            <h6 class="text-muted-custom small fw-bold text-uppercase mb-1">Total Thoughts Saved</h6>
                            <h3 class="fw-bold m-0 text-white"><?= $stats['notes'] ?></h3>
                        </div>
                        <i class="bi bi-sticky-fill fs-2 text-purple-light opacity-50"></i>
                    </div>
                </div>
                <div class="col-md-4 mb-3 mb-md-0">
                    <div class="card custom-card stat-box p-3 shadow-sm d-flex flex-row align-items-center justify-content-between" style="border-left-color: #ff9e00 !important;">
                        <div>
                            <h6 class="text-muted-custom small fw-bold text-uppercase mb-1">Active Deadlines</h6>
                            <h3 class="fw-bold m-0 text-white"><?= ($stats['reminders'] - $stats['completed']) ?></h3>
                        </div>
                        <i class="bi bi-bell-fill fs-2 text-warning opacity-50"></i>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card custom-card stat-box p-3 shadow-sm d-flex flex-row align-items-center justify-content-between" style="border-left-color: #198754 !important;">
                        <div>
                            <h6 class="text-muted-custom small fw-bold text-uppercase mb-1">Reminders Cleared</h6>
                            <h3 class="fw-bold m-0 text-white"><?= $stats['completed'] ?></h3>
                        </div>
                        <i class="bi bi-check-circle-fill fs-2 text-success opacity-50"></i>
                    </div>
                </div>
            </div>

            <?php if (!empty($urgent_reminders)): ?>
                <div class="card urgent-alert-banner p-3 text-white mb-5 shadow-sm">
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <i class="bi bi-exclamation-triangle-fill text-warning fs-5"></i>
                        <h5 class="fw-bold m-0 text-uppercase tracking-wider small">Urgent Attention Required</h5>
                    </div>
                    <ul class="m-0 ps-3 small row">
                        <?php foreach ($urgent_reminders as $urgent): ?>
                            <li class="col-md-6 mb-1">
                                <strong><?= htmlspecialchars($urgent['title']) ?></strong> — 
                                <span class="text-warning">Due in less than 24h</span> (<?= date('g:i A today', strtotime($urgent['reminder_date'])) ?>)
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div class="row align-items-center mb-4">
                <div class="col-md-6">
                    <h2 class="fw-bold m-0" style="color: #f1edfa;">My Workspace</h2>
                </div>
                <div class="col-md-6 mt-3 mt-md-0">
                    <form method="GET" action="index.php" class="d-flex gap-2">
                        <input type="text" name="search" class="form-control" placeholder="Search entries..." value="<?= htmlspecialchars($search) ?>">
                        <button type="submit" class="btn btn-purple"><i class="bi bi-search"></i></button>
                    </form>
                </div>
            </div>

            <div class="d-flex gap-2 mb-5">
                <a href="index.php?filter=all" class="btn btn-sm btn-filter <?= $filter === 'all' ? 'active' : '' ?>">All Workspace</a>
                <a href="index.php?filter=notes" class="btn btn-sm btn-filter <?= $filter === 'notes' ? 'active' : '' ?>"><i class="bi bi-sticky me-1"></i>Notes</a>
                <a href="index.php?filter=reminders" class="btn btn-sm btn-filter <?= $filter === 'reminders' ? 'active' : '' ?>"><i class="bi bi-bell me-1"></i>Reminders</a>
            </div>

            <div class="row">
                <div class="col-lg-4 mb-4">
                    <div class="card custom-card p-4 shadow-sm">
                        <h4 class="fw-bold mb-4 text-purple-light">Create Entry</h4>
                        <form action="index.php" method="POST">
                            <div class="mb-4">
                                <label class="form-label small fw-bold text-muted-custom">ENTRY TYPE</label>
                                <div class="btn-group w-100" role="group">
                                    <input type="radio" class="btn-check" name="type" id="typeNote" value="note" checked onclick="toggleFields('note')">
                                    <label class="btn btn-outline-purple" for="typeNote"><i class="bi bi-sticky me-1"></i>Note</label>
                                    <input type="radio" class="btn-check" name="type" id="typeReminder" value="reminder" onclick="toggleFields('reminder')">
                                    <label class="btn btn-outline-purple" for="typeReminder"><i class="bi bi-bell me-1"></i>Reminder</label>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="title" class="form-label small fw-bold text-muted-custom">TITLE</label>
                                <input type="text" class="form-control" id="title" name="title" required placeholder="What's happening?">
                            </div>

                            <div class="mb-3">
                                <label for="category" class="form-label small fw-bold text-muted-custom">CATEGORY TAG</label>
                                <select class="form-select" id="category" name="category">
                                    <option value="Personal">Personal</option>
                                    <option value="Work">Work</option>
                                    <option value="Idea">Idea</option>
                                    <option value="Urgent">Urgent</option>
                                </select>
                            </div>

                            <div class="mb-3" id="dateGroup" style="display: none;">
                                <label for="reminder_date" class="form-label small fw-bold text-muted-custom">DUE DATE & TIME</label>
                                <input type="datetime-local" class="form-control" id="reminder_date" name="reminder_date">
                            </div>

                            <div class="mb-4">
                                <label for="content" class="form-label small fw-bold text-muted-custom">DETAILS</label>
                                <textarea class="form-control" id="content" name="content" rows="4" placeholder="Drop your thoughts here..."></textarea>
                            </div>

                            <button type="submit" class="btn btn-purple w-100 py-2 fw-bold">Add to Board</button>
                        </form>
                    </div>
                </div>

                <div class="col-lg-8">
                    <div class="row">
                        <?php if (empty($items)): ?>
                            <div class="col-12 text-center py-5">
                                <i class="bi bi-moon-stars text-muted-custom display-3"></i>
                                <p class="text-muted-custom mt-3">Your dashboard is pristine clear.</p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($items as $item): ?>
                                <div class="col-md-6 mb-4">
                                    <div class="card h-100 custom-card <?= $item['is_pinned'] ? 'pinned-card' : '' ?> <?= $item['is_completed'] ? 'completed-item' : '' ?>">
                                        <div class="card-body d-flex flex-column justify-content-between p-4">
                                            <div>
                                                <div class="d-flex justify-content-between align-items-center mb-3">
                                                    <span class="badge rounded-pill px-2.5 py-1.5" style="<?= getCategoryBadgeStyle($item['category']) ?>">
                                                        <?= htmlspecialchars($item['category']) ?>
                                                    </span>
                                                    
                                                    <form action="index.php" method="POST" class="m-0">
                                                        <input type="hidden" name="pin_id" value="<?= $item['id'] ?>">
                                                        <button type="submit" class="btn btn-link p-0 pin-btn <?= $item['is_pinned'] ? 'pin-active' : '' ?>">
                                                            <i class="bi <?= $item['is_pinned'] ? 'bi-pin-angle-fill' : 'bi-pin-angle' ?> fs-5"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                                <h5 class="card-title fw-bold text-white mb-2">
                                                    <?= htmlspecialchars($item['title']) ?>
                                                </h5>
                                                <?php if (!empty($item['content'])): ?>
                                                    <p class="card-text text-purple-light opacity-75 small"><?= nl2br(htmlspecialchars($item['content'])) ?></p>
                                                <?php endif; ?>
                                            </div>

                                            <div class="mt-4 pt-3" style="border-top: 1px solid #2c2245;">
                                                <?php if ($item['type'] === 'reminder' && !empty($item['reminder_date'])): ?>
                                                    <div class="small mb-3 fw-medium" style="color: #d4afff;">
                                                        <i class="bi bi-clock-history me-1"></i> Due: <?= date('M d, g:i A', strtotime($item['reminder_date'])) ?>
                                                    </div>
                                                <?php endif; ?>

                                                <div class="d-flex justify-content-between align-items-center">
                                                    <?php if ($item['type'] === 'reminder'): ?>
                                                        <form action="index.php" method="POST" class="m-0">
                                                            <input type="hidden" name="toggle_id" value="<?= $item['id'] ?>">
                                                            <button type="submit" class="btn btn-sm btn-link p-0 text-decoration-none small <?= $item['is_completed'] ? 'text-success' : 'text-purple-light' ?>">
                                                                <i class="bi <?= $item['is_completed'] ? 'bi-check-circle-fill' : 'bi-circle' ?> me-1"></i>
                                                                <?= $item['is_completed'] ? 'Finished' : 'Mark Done' ?>
                                                            </button>
                                                        </form>
                                                    <?php else: ?>
                                                        <div></div>
                                                    <?php endif; ?>

                                                    <form action="index.php" method="POST" class="m-0">
                                                        <input type="hidden" name="delete_id" value="<?= $item['id'] ?>">
                                                        <button type="submit" class="btn btn-link text-danger opacity-75 p-0 text-decoration-none small" onclick="return confirm('Delete item permanently?')">
                                                            <i class="bi bi-trash3"></i> Remove
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function toggleFields(type) {
            const dateGroup = document.getElementById('dateGroup');
            const dateInput = document.getElementById('reminder_date');
            if (type === 'reminder') {
                dateGroup.style.display = 'block';
                dateInput.required = true;
            } else {
                dateGroup.style.display = 'none';
                dateInput.required = false;
                dateInput.value = '';
            }
        }

        function switchAuthMode(e) {
            e.preventDefault();
            const action = document.getElementById('authAction');
            const title = document.getElementById('authTitle');
            const subtitle = document.getElementById('authSubtitle');
            const btn = document.getElementById('authBtn');
            const toggleLink = document.getElementById('toggleAuthMode');

            if (action.value === 'login') {
                action.value = 'register';
                title.innerText = 'Create Account';
                subtitle.innerText = 'Register an exclusive key for your workspace data.';
                btn.innerText = 'Register Account';
                toggleLink.innerText = 'Already have an account? Sign In';
            } else {
                action.value = 'login';
                title.innerText = 'Sign In';
                subtitle.innerText = 'Access your private workspace environment.';
                btn.innerText = 'Enter Dashboard';
                toggleLink.innerText = 'New here? Create private account';
            }
        }
    </script>
</body>
</html>