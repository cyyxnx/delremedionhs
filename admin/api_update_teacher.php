<?php
session_start();
header('Content-Type: application/json'); 

// --- 1. Authorization ---
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
include("../config/db.php");
include "../includes/admin_log.php";

// --- 2. Input Validation ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['id']) || intval($_POST['id']) <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid request. Missing Teacher ID.']);
    exit;
}

$teacher_pk = intval($_POST['id']); // ID from 'teachers' table

// Check required fields
if (empty($_POST['teacher_id']) || empty($_POST['first_name']) || empty($_POST['last_name']) || empty($_POST['email']) || empty($_POST['gender'])) {
    echo json_encode(['success' => false, 'message' => 'All fields (including Gender) are required.']);
    exit;
}

$new_teacher_id = trim($_POST['teacher_id']);
$new_email = trim($_POST['email']);

// ======================================================
// 3. FETCH REAL IDS FROM DB (Trust DB, not Form)
// ======================================================
$stmt_ids = $conn->prepare("SELECT user_id, teacher_id FROM teachers WHERE id = ?");
$stmt_ids->bind_param("i", $teacher_pk);
$stmt_ids->execute();
$res_ids = $stmt_ids->get_result();

if ($res_ids->num_rows === 0) {
    echo json_encode(['success' => false, 'message' => 'Teacher record not found in database.']);
    exit;
}

$row_ids = $res_ids->fetch_assoc();
$real_user_id = $row_ids['user_id']; // The actual User ID linked to this teacher
$current_teacher_id_str = $row_ids['teacher_id'];

// ======================================================
// 4. DUPLICATE CHECKS
// ======================================================

// A. Check if Teacher ID is taken by SOMEONE ELSE
if ($new_teacher_id !== $current_teacher_id_str) {
    $stmt_dup_tid = $conn->prepare("SELECT id FROM teachers WHERE teacher_id = ? AND id != ?");
    $stmt_dup_tid->bind_param("si", $new_teacher_id, $teacher_pk);
    $stmt_dup_tid->execute();
    if ($stmt_dup_tid->get_result()->num_rows > 0) {
        echo json_encode(['success' => false, 'message' => 'Error: Teacher ID ' . $new_teacher_id . ' is already taken.']);
        exit;
    }
}

// B. Check if Email is taken by SOMEONE ELSE (Detailed Debugging)
// We exclude the $real_user_id from the check.
$stmt_dup_email = $conn->prepare("SELECT id, role FROM users WHERE username = ? AND id != ?");
$stmt_dup_email->bind_param("si", $new_email, $real_user_id);
$stmt_dup_email->execute();
$res_dup_email = $stmt_dup_email->get_result();

if ($res_dup_email->num_rows > 0) {
    $dup_row = $res_dup_email->fetch_assoc();
    // This message tells you exactly where the conflict is
    echo json_encode(['success' => false, 'message' => "Error: The email '$new_email' is already used by User ID: " . $dup_row['id'] . " (Role: " . $dup_row['role'] . ")."]);
    exit;
}

// ======================================================
// 5. PERFORM UPDATES
// ======================================================
mysqli_begin_transaction($conn);

try {
    // Update Teachers Table
    $stmt_update_t = $conn->prepare("UPDATE teachers SET 
        teacher_id=?, first_name=?, last_name=?, gender=?,
        email=?, phone=?, address=? 
        WHERE id=?");

    $stmt_update_t->bind_param("sssssssi", 
        $new_teacher_id, 
        $_POST['first_name'], 
        $_POST['last_name'], 
        $_POST['gender'], 
        $new_email, 
        $_POST['phone'], 
        $_POST['address'], 
        $teacher_pk
    );
    $stmt_update_t->execute();

    // Update Users Table
    $password = $_POST['password'];
    $password_changed = false;

    if (!empty($password)) {
        $hashed = password_hash($password, PASSWORD_BCRYPT);
        $stmt_update_u = $conn->prepare("UPDATE users SET username = ?, password = ? WHERE id = ?");
        $stmt_update_u->bind_param("ssi", $new_email, $hashed, $real_user_id);
        $password_changed = true;
    } else {
        $stmt_update_u = $conn->prepare("UPDATE users SET username = ? WHERE id = ?");
        $stmt_update_u->bind_param("si", $new_email, $real_user_id);
    }
    $stmt_update_u->execute();

    mysqli_commit($conn);

    // Logging
    $admin = $_SESSION['username'] ?? "Admin";
    $desc = "Updated teacher: {$_POST['first_name']} {$_POST['last_name']} ($new_teacher_id)";
    if ($password_changed) $desc .= " [Pass Updated]";

    if (function_exists('logAdminAction')) {
        logAdminAction($admin, 'updated_teacher', $desc);
    } else {
        $conn->query("INSERT INTO admin_logs (admin_username, action_type, description, date_time) VALUES ('$admin', 'updated_teacher', '$desc', NOW())");
    }

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    mysqli_rollback($conn);
    echo json_encode(['success' => false, 'message' => 'DB Error: ' . $e->getMessage()]);
}
?>