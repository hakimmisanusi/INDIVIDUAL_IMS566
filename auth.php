<?php
session_start();
$db = new PDO('sqlite:notes_reminders.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Create the users table if it doesn't exist yet
$db->exec("CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT UNIQUE NOT NULL,
    password TEXT NOT NULL
)");

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!empty($username) && !empty($password)) {
        if ($action === 'register') {
            // Securely hash the user's password
            $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
            try {
                $stmt = $db->prepare("INSERT INTO users (username, password) VALUES (?, ?)");
                $stmt->execute([$username, $hashedPassword]);
                $_SESSION['user_id'] = $db->lastInsertId();
                $_SESSION['username'] = $username;
                header("Location: index.php"); exit;
            } catch (PDOException $e) {
                $error = "Username already taken!";
            }
        } elseif ($action === 'login') {
            $stmt = $db->prepare("SELECT * FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                header("Location: index.php"); exit;
            } else {
                $error = "Invalid username or password!";
            }
        }
    } else {
        $error = "All fields are required!";
    }
    
    $_SESSION['auth_error'] = $error;
    header("Location: index.php"); exit;
}

// Handle Logout
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php"); exit;
}
?>