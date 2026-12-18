<?php
// Start session if it hasn't been started yet
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// =========================================================
// STRICT SESSION KILLER (Prevents "Back Button" logins)
// =========================================================
if (isset($_GET['logout']) && $_GET['logout'] === 'true') {
    // 1. Clear all session variables
    $_SESSION = array();

    // 2. Completely delete the session cookie from the browser
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }

    // 3. Destroy the session on the server
    session_destroy();

    // 4. Redirect to trigger the success toast without the 'true' parameter
    header("Location: index.php?logout=success");
    exit();
}

require_once 'includes/config.php';
require_once 'includes/functions.php';

// Prepare Toast Notification Data
$toast_msg = '';
$toast_type = '';

if (isset($_GET['error'])) {
    $error_code = $_GET['error'];
    $error_messages = [
        'empty_fields' => 'Please fill in all fields.',
        'invalid_credentials' => 'Invalid credentials. Please try again.',
        'blocked' => 'Account blocked. Please contact the administrator.',
        'session' => 'Session expired. Please sign in again.'
    ];
    $toast_msg = $error_messages[$error_code] ?? 'An authentication error occurred.';
    $toast_type = 'error';
} elseif (isset($_GET['logout']) && $_GET['logout'] === 'success') {
    $toast_msg = 'You have been securely logged out.';
    $toast_type = 'success';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SRMS | Secure Login</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        #toast-container { position: fixed; bottom: 20px; right: 20px; z-index: 9999; display: flex; flex-direction: column; gap: 10px; }
        .toast { background: #fff; padding: 15px 25px; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.15); transform: translateX(150%); transition: transform 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); border-left: 5px solid; font-weight: 600; display: flex; align-items: center; gap: 10px; }
        .toast.show { transform: translateX(0); }
        .toast-success { border-left-color: #10b981; color: #065f46; }
        .toast-error { border-left-color: #ef4444; color: #991b1b; }
    </style>
</head>
<body>
    <div class="landing-container">
        <main class="split-view">
            
            <section class="project-details">
                <h1>Student Result <br>Management System</h1>
                <p>The institutional hub for academic excellence, real-time result tracking, and performance analytics.</p>
                
                <div class="feature-grid">
                    <div class="feature-item"><i>✨</i> <b>Performance Analytics</b></div>
                    <div class="feature-item"><i>👨‍🏫</i> <b>Faculty Portal</b></div>
                    <div class="feature-item"><i>📊</i> <b>Live Results</b></div>
                    <div class="feature-item"><i>🛡️</i> <b>Secure Access</b></div>
                </div>
            </section>

            <section class="login-card">
                <h2 style="margin-bottom: 0.25rem;">Sign In</h2>
                <p style="color: var(--text-muted); font-size: 0.95rem; margin-bottom: 2.5rem;">Welcome back! Please enter your details.</p>
                
                <form action="login_action.php" method="POST">
                    <div class="form-group">
                        <label>Email or Roll Number</label>
                        <input type="text" name="username" class="form-control" placeholder="Enter your ID or Email" required>
                    </div>
                    
                    <div class="form-group" style="margin-bottom: 2rem;">
                        <label>Password</label>
                        <input type="password" name="password" class="form-control" placeholder="••••••••" required>
                    </div>
                    
                    <button type="submit" class="btn btn-primary btn-block">Access Dashboard</button>
                </form>
                
                <p style="margin-top: 2rem; font-size: 0.85rem; text-align: center; color: var(--text-muted);">
                    Forgot your credentials? Contact your Administrator.
                </p>
            </section>
            
        </main>
    </div>

    <div id="toast-container"></div>

    <script>
        // Toast Notification System
        function showToast(message, type = 'success') {
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            toast.className = `toast toast-${type}`;
            toast.innerHTML = type === 'success' ? `✅ ${message}` : `⚠️ ${message}`;
            container.appendChild(toast);
            
            // Trigger animation
            setTimeout(() => toast.classList.add('show'), 10);
            
            // Remove after 4 seconds
            setTimeout(() => {
                toast.classList.remove('show');
                setTimeout(() => toast.remove(), 400);
            }, 4000);
        }

        // Trigger PHP injected toasts
        <?php if(!empty($toast_msg)): ?> 
            showToast("<?php echo addslashes($toast_msg); ?>", "<?php echo $toast_type; ?>"); 
        <?php endif; ?>
    </script>
</body>
</html>