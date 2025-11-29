<?php
session_start();
header('Content-Type: application/json'); // Important: Set content type to JSON

// --- Authorization & DB ---
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
include("../config/db.php");
include "../includes/admin_log.php";

// --- Input Validation ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['id']) || intval($_POST['id']) <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid request method or missing ID.']);
    exit;
}

$id = intval($_POST['id']);

if (empty($_POST['student_id']) || empty($_POST['first_name']) || empty($_POST['last_name'])) {
    echo json_encode(['success' => false, 'message' => 'Student ID, First Name, and Last Name are required.']);
    exit;
}

// --- Check for Duplicate Student ID ---
$stmt_check_id = $conn->prepare("SELECT id FROM students WHERE student_id = ? AND id != ?");
$stmt_check_id->bind_param("si", $_POST['student_id'], $id);
$stmt_check_id->execute();

if ($stmt_check_id->get_result()->num_rows > 0) {
    echo json_encode(['success' => false, 'message' => 'Student ID already exists for another student. Please use a unique one.']);
    exit;
}

// --- FETCH OLD DATA FOR LOG ---
$old = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT 
        s.*, 
        gl.name AS grade_name, 
        sec.name AS section_name
    FROM students s
    LEFT JOIN grade_levels gl ON gl.id = s.grade_level_id
    LEFT JOIN sections sec ON sec.id = s.section_id
    WHERE s.id = $id
"));

$old_fullname = ($old['first_name'] ?? '') . " " . ($old['last_name'] ?? '');
$old_student_id = $old['student_id'] ?? '';
$old_grade = $old['grade_name'] ?? '';
$old_section = $old['section_name'] ?? '';
$old_gender = $old['gender'] ?? ''; // Capture old gender

// --- Prepare and Execute Update ---
try {
    // Added 'gender=?' to the query
    $stmt_update = $conn->prepare("UPDATE students SET 
        student_id=?, first_name=?, last_name=?, middle_initial=?, gender=?,
        address=?, email=?, birthday=?, contact_number=?, 
        grade_level_id=?, section_id=? 
        WHERE id=?");
            
    // Added 's' to type string (sssssssssiii) and $_POST['gender'] to parameters
    $stmt_update->bind_param("sssssssssiii", 
        $_POST['student_id'], 
        $_POST['first_name'], 
        $_POST['last_name'], 
        $_POST['middle_initial'],
        $_POST['gender'], // Added Gender
        $_POST['address'], 
        $_POST['email'], 
        $_POST['birthday'], 
        $_POST['contact_number'],
        $_POST['grade_level_id'], 
        $_POST['section_id'],
        $id
    );

    if ($stmt_update->execute()) {

        // --- FETCH NEW DATA FOR LOG ---
        $new = mysqli_fetch_assoc(mysqli_query($conn, "
            SELECT 
                s.*, 
                gl.name AS grade_name, 
                sec.name AS section_name
            FROM students s
            LEFT JOIN grade_levels gl ON gl.id = s.grade_level_id
            LEFT JOIN sections sec ON sec.id = s.section_id
            WHERE s.id = $id
        "));

        $new_fullname = ($new['first_name'] ?? '') . " " . ($new['last_name'] ?? '');
        $new_student_id = $new['student_id'] ?? '';
        $new_grade = $new['grade_name'] ?? '';
        $new_section = $new['section_name'] ?? '';
        $new_gender = $new['gender'] ?? '';

        // --- ADMIN LOG ---
        $admin_username = $_SESSION['username'] ?? "Admin";

        $description = "Updated student: 
            ID $old_student_id → $new_student_id, 
            Name $old_fullname → $new_fullname, 
            Gender $old_gender → $new_gender,
            Grade $old_grade → $new_grade, 
            Section $old_section → $new_section";

        $description = trim(preg_replace('/\s+/', ' ', $description)); // Clean spaces

        $stmt_log = $conn->prepare("
            INSERT INTO admin_logs (admin_username, description, date_time) 
            VALUES (?, ?, NOW())
        ");
        $stmt_log->bind_param("ss", $admin_username, $description);
        $stmt_log->execute();

        echo json_encode(['success' => true]);
    } else {
        throw new Exception($stmt_update->error);
    }

} catch (Exception $e) {
     error_log("Error updating student ID $id: " . $e->getMessage());
     echo json_encode(['success' => false, 'message' => 'Database error during update. Please check server logs.']);
}
?>