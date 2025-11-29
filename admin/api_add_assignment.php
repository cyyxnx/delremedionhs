<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

include("../config/db.php");
include "../includes/admin_log.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

$teacher_id = isset($_POST['teacher_id']) ? intval($_POST['teacher_id']) : 0;
$section_id = isset($_POST['section_id']) ? intval($_POST['section_id']) : 0;
$subject_id = isset($_POST['subject_id']) ? intval($_POST['subject_id']) : 0;

// FIX 1: Fetch the active school year from the session or default setting
$school_year = $_SESSION['school_year'] ?? '2025-2026'; 

if ($teacher_id <= 0 || $section_id <= 0 || $subject_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Missing required fields (Teacher, Section, Subject).']);
    exit;
}

try {
    $conn->begin_transaction();

    // --- Lookup the correct user_id from teachers table ---
    // (This acts as a validation step to ensure the teacher exists)
    $stmt_lookup = $conn->prepare("SELECT user_id FROM teachers WHERE user_id = ?");
    $stmt_lookup->bind_param("i", $teacher_id);
    $stmt_lookup->execute();
    $result_lookup = $stmt_lookup->get_result();
    if ($result_lookup->num_rows === 0) {
        throw new Exception("Teacher not found.");
    }
    $user_id = $result_lookup->fetch_assoc()['user_id'];

    // --- Assign selected subject ---
    // FIX 2: Added 'school_year' to INSERT and bind_param
    $stmt_insert = $conn->prepare("INSERT INTO teacher_assignments (teacher_id, section_id, subject_id, school_year) VALUES (?, ?, ?, ?)");
    $stmt_insert->bind_param("iiis", $user_id, $section_id, $subject_id, $school_year);
    
    if (!$stmt_insert->execute()) {
        throw new Exception("Execute failed: " . $stmt_insert->error);
    }

    // --- Log admin activity ---
    $admin_username = $_SESSION['username'] ?? 'Admin';
    $section_name = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name FROM sections WHERE id = $section_id"))['name'] ?? '';
    $subject_name = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name FROM subjects WHERE id = $subject_id"))['name'] ?? '';
    $teacher_name = mysqli_fetch_assoc(mysqli_query($conn, "SELECT CONCAT(first_name,' ',last_name) AS name FROM teachers WHERE user_id = $user_id"))['name'] ?? '';

    $description = "Assigned teacher $teacher_name to $subject_name for section $section_name (SY: $school_year)";

    $stmt_log = $conn->prepare("INSERT INTO admin_logs (admin_username, description, date_time) VALUES (?, ?, NOW())");
    $stmt_log->bind_param("ss", $admin_username, $description);
    $stmt_log->execute();

    // --- Assign child subjects if any ---
    $stmt_child = $conn->prepare("SELECT id FROM subjects WHERE parent_subject_id = ?");
    $stmt_child->bind_param("i", $subject_id);
    $stmt_child->execute();
    $child_result = $stmt_child->get_result();

    while ($child = $child_result->fetch_assoc()) {
        $child_id = $child['id'];
        // FIX 3: Added 'school_year' to child INSERT as well
        $stmt_insert_child = $conn->prepare("INSERT IGNORE INTO teacher_assignments (teacher_id, section_id, subject_id, school_year) VALUES (?, ?, ?, ?)");
        $stmt_insert_child->bind_param("iiis", $user_id, $section_id, $child_id, $school_year);
        if (!$stmt_insert_child->execute()) {
            throw new Exception("Child execute failed: " . $stmt_insert_child->error);
        }
    }

    $conn->commit();
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    $conn->rollback();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>