<?php
session_start();
include("../config/db.php");
include "../includes/admin_log.php";

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = intval($_POST['id']);
    $name = trim($_POST['name']);
    $grade_level_id = intval($_POST['grade_level_id']);
    $is_special = isset($_POST['is_special']) ? 1 : 0;

    if (empty($id) || empty($name) || empty($grade_level_id)) {
        echo json_encode(['status' => 'error', 'message' => 'Missing required fields.']);
        exit;
    }

    // ---------- FETCH OLD DATA FOR LOG ----------
    $old = mysqli_fetch_assoc(mysqli_query($conn, "
        SELECT s.name, g.name AS grade_name, s.is_special 
        FROM sections s
        LEFT JOIN grade_levels g ON g.id = s.grade_level_id
        WHERE s.id = $id
    "));

    $old_name = $old['name'] ?? '';
    $old_grade = $old['grade_name'] ?? '';
    $old_special = ($old['is_special'] ?? 0) ? "Yes" : "No";

    // ---------- UPDATE SECTION ----------
    $stmt = $conn->prepare("UPDATE sections SET name = ?, grade_level_id = ?, is_special = ? WHERE id = ?");
    $stmt->bind_param("siii", $name, $grade_level_id, $is_special, $id);

    if ($stmt->execute()) {

        // ---------- FETCH NEW DATA FOR LOG ----------
        $new = mysqli_fetch_assoc(mysqli_query($conn, "
            SELECT s.name, g.name AS grade_name, s.is_special 
            FROM sections s
            LEFT JOIN grade_levels g ON g.id = s.grade_level_id
            WHERE s.id = $id
        "));

        $new_name = $new['name'] ?? '';
        $new_grade = $new['grade_name'] ?? '';
        $new_special = ($new['is_special'] ?? 0) ? "Yes" : "No";

        // ---------- CREATE ADMIN LOG ----------
        $admin_username = $_SESSION['username'] ?? "Admin";

        $description = "Updated section: '$old_name' → '$new_name', "
                     . "Grade Level: $old_grade → $new_grade, "
                     . "Special: $old_special → $new_special";

        $stmt_log = $conn->prepare("INSERT INTO admin_logs (admin_username, description, date_time) VALUES (?, ?, NOW())");
        $stmt_log->bind_param("ss", $admin_username, $description);
        $stmt_log->execute();

        echo json_encode(['status' => 'success', 'message' => 'Section updated successfully!']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Failed to update section.']);
    }
} else {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
}
?>