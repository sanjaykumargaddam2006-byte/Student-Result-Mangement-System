<?php
require_once 'includes/config.php';
require_once 'includes/functions.php';

$setup_complete = false;
$toast_msg = '';
$toast_type = '';
$tables_exist = false;
$admin_exists = false;

// Check if tables exist
$result = $conn->query("SHOW TABLES");
if ($result && $result->num_rows > 0) {
    $tables_exist = true;
    $admin_check = $conn->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
    if ($admin_check && $admin_check->num_rows > 0) {
        $admin_exists = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['setup_action'])) {
    $action = sanitizeInput($_POST['setup_action']);

    if ($action === 'create_tables' && !$tables_exist) {
        if (createTables($conn)) {
            $toast_msg = "Database tables created successfully!";
            $toast_type = "success";
            $tables_exist = true;
        } else {
            $toast_msg = "Error creating tables: " . htmlspecialchars($conn->error);
            $toast_type = "error";
        }
    }

    if ($action === 'create_admin' && !$admin_exists) {
        $admin_email = trim($_POST['admin_email'] ?? '');
        $admin_password = trim($_POST['admin_password'] ?? '');

        if (!empty($admin_email) && !empty($admin_password)) {
            $admin_email = $conn->real_escape_string($admin_email);
            $admin_password = $conn->real_escape_string($admin_password);

            $query = "INSERT INTO users (email, password, role, status) VALUES ('$admin_email', '$admin_password', 'admin', 'active')";

            if ($conn->query($query)) {
                $toast_msg = "Admin account created successfully! You can now login.";
                $toast_type = "success";
                $admin_exists = true;
                $setup_complete = true;
            } else {
                $toast_msg = "Error creating admin: " . htmlspecialchars($conn->error);
                $toast_type = "error";
            }
        } else {
            $toast_msg = "Please fill in all fields.";
            $toast_type = "error";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Setup | SRMS</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        #toast-container { position: fixed; bottom: 20px; right: 20px; z-index: 9999; display: flex; flex-direction: column; gap: 10px; }
        .toast { background: #fff; padding: 15px 25px; border-radius: 8px; box-shadow: var(--shadow-lg); transform: translateX(150%); transition: transform 0.4s; border-left: 5px solid; font-weight: 600; display: flex; gap: 10px; }
        .toast.show { transform: translateX(0); }
        .toast-success { border-left-color: #10b981; color: #065f46; }
        .toast-error { border-left-color: #ef4444; color: #991b1b; }
    </style>
</head>
<body style="display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 2rem;">
    
    <div class="card" style="width: 100%; max-width: 500px; padding: 3rem;">
        <div style="text-align: center; margin-bottom: 2rem;">
            <h1 style="color: var(--primary); margin-bottom: 0.5rem;">System Setup</h1>
            <p style="color: var(--text-muted);">Initialize your Student Result Management System</p>
        </div>

        <?php if (!$tables_exist): ?>
            <p style="margin-bottom: 1.5rem; text-align: center; font-weight: 600;">Step 1: Initialize Database</p>
            <form method="POST">
                <input type="hidden" name="setup_action" value="create_tables">
                <button type="submit" class="btn btn-primary btn-block">Create Database Tables</button>
            </form>
        <?php elseif (!$admin_exists): ?>
            <div style="background: var(--success-bg); color: var(--success); padding: 1rem; border-radius: var(--radius-sm); margin-bottom: 1.5rem; text-align: center; font-weight: 600;">
                ✓ Database tables verified
            </div>
            <p style="margin-bottom: 1.5rem; text-align: center; font-weight: 600;">Step 2: Create Master Admin</p>
            
            <form method="POST">
                <div class="form-group">
                    <label>Admin Email</label>
                    <input type="email" name="admin_email" class="form-control" placeholder="admin@institute.edu" required>
                </div>
                <div class="form-group" style="margin-bottom: 2rem;">
                    <label>Admin Password</label>
                    <input type="password" name="admin_password" class="form-control" placeholder="Enter secure password" required>
                </div>
                <input type="hidden" name="setup_action" value="create_admin">
                <button type="submit" class="btn btn-success btn-block">Create Admin Account</button>
            </form>
        <?php else: ?>
            <div style="background: var(--success-bg); color: var(--success); padding: 1.5rem; border-radius: var(--radius-sm); text-align: center; margin-bottom: 2rem;">
                <h3 style="color: var(--success); margin-bottom: 0.5rem;">System Initialized!</h3>
                <p style="margin: 0;">The database and master admin are fully set up.</p>
            </div>
            <a href="index.php" class="btn btn-primary btn-block">Proceed to Login</a>
        <?php endif; ?>
    </div>

    <div id="toast-container"></div>
    <script>
        function showToast(message, type = 'success') {
            const container = document.getElementById('toast-container');
            const toast = document.createElement('div');
            toast.className = `toast toast-${type}`;
            toast.innerHTML = type === 'success' ? `✅ ${message}` : `⚠️ ${message}`;
            container.appendChild(toast);
            setTimeout(() => toast.classList.add('show'), 10);
            setTimeout(() => { toast.classList.remove('show'); setTimeout(() => toast.remove(), 400); }, 3000);
        }
        <?php if(!empty($toast_msg)): ?> showToast("<?php echo addslashes($toast_msg); ?>", "<?php echo $toast_type; ?>"); <?php endif; ?>
    </script>
</body>
</html>