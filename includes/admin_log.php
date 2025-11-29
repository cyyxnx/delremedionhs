<?php
include_once "../config/db.php"; // adjust path if needed

/**
 * Logs an admin action into the admin_logs table.
 *
 * @param string $admin_username Username of the admin performing the action
 * @param string $action_type Short identifier like 'posted_grade', 'added_teacher'
 * @param string $description Human-readable description of the action
 * @return void
 */
function logAdminAction($admin_username, $action_type, $description) {
    global $conn;
    $stmt = $conn->prepare("INSERT INTO admin_logs (admin_username, action_type, description) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $admin_username, $action_type, $description);
    $stmt->execute();
    $stmt->close();
}
?>
