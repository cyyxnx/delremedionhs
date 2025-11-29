<?php
session_start();
header('Content-Type: application/json');

// --- Authorization & DB ---
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

include("../config/db.php");
include "../includes/admin_log.php";

// --- Input Validation ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['assignment_id']) || intval($_POST['assignment_id']) <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid request method or missing assignment ID.']);
    exit;
}

$assignment_id = intval($_POST['assignment_id']);
$teacher_user_id = isset($_POST['teacher_id']) ? intval($_POST['teacher_id']) : 0; // user_id from users table

if ($teacher_user_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Missing Teacher selection.']);
    exit;
}

try {

    // --- 1. Update main assignment ---
    $stmt_update = $conn->prepare("UPDATE teacher_assignments SET teacher_id = ? WHERE id = ?");
    $stmt_update->bind_param("ii", $teacher_user_id, $assignment_id);
    $stmt_update->execute();

    // --- 2. Fetch subject_id & section_id for log and child update ---
    $get_sub = $conn->prepare("SELECT subject_id, section_id FROM teacher_assignments WHERE id = ?");
    $get_sub->bind_param("i", $assignment_id);
    $get_sub->execute();
    $res_sub = $get_sub->get_result();

    if ($res_sub->num_rows == 0) {
        echo json_encode(['success' => false, 'message' => 'Assignment not found.']);
        exit;
    }

    $data = $res_sub->fetch_assoc();
    $subject_id = $data['subject_id'];
    $section_id = $data['section_id'];

    // --- 3. Update child subjects ---
    $child_query = $conn->prepare("SELECT id FROM subjects WHERE parent_subject_id = ?");
    $child_query->bind_param("i", $subject_id);
    $child_query->execute();
    $child_result = $child_query->get_result();

    while ($child = $child_result->fetch_assoc()) {
        $child_id = $child['id'];

        $update_child = $conn->prepare("
            UPDATE teacher_assignments
            SET teacher_id = ?
            WHERE section_id = ? AND subject_id = ?
        ");
        $update_child->bind_param("iii", $teacher_user_id, $section_id, $child_id);
        $update_child->execute();
    }

    // --- 4. ADMIN LOGGING ---
    $admin_username = $_SESSION['username'] ?? 'Admin';

    // Fetch names for the log
    $section_name = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name FROM sections WHERE id = $section_id"))['name'] ?? '';
    $subject_name = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name FROM subjects WHERE id = $subject_id"))['name'] ?? '';
    $teacher_name = mysqli_fetch_assoc(mysqli_query($conn, "SELECT CONCAT(first_name,' ',last_name) AS name FROM teachers WHERE user_id = $teacher_user_id"))['name'] ?? '';

    $description = "Updated assignment: Assigned $teacher_name to $subject_name – Section $section_name";

    $stmt_log = $conn->prepare("INSERT INTO admin_logs (admin_username, description, date_time) VALUES (?, ?, NOW())");
    $stmt_log->bind_param("ss", $admin_username, $description);
    $stmt_log->execute();

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    error_log("Error updating assignment ID $assignment_id: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Database error during update.']);
}
?>