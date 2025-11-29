<?php
session_start();
include("../config/db.php");
include "../includes/admin_log.php";

header('Content-Type: application/json');

// 1. Security Checks
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // 2. Verify Admin Password
    $password = $_POST['password'];
    $admin_id = $_SESSION['user_id'];
    
    $stmt = $conn->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $res = $stmt->get_result();
    $user = $res->fetch_assoc();

    if (!$user || !password_verify($password, $user['password'])) {
        echo json_encode(['success' => false, 'message' => 'Incorrect password. Rollover aborted.']);
        exit;
    }

    // 3. Get Current Year settings
    $set_q = $conn->query("SELECT current_school_year FROM system_settings WHERE id = 1");
    $current_year = $set_q->fetch_assoc()['current_school_year']; // e.g., "2025-2026"

    // Calculate Next Year (e.g., "2026-2027")
    $parts = explode('-', $current_year);
    $start = intval($parts[0]) + 1;
    $end = intval($parts[1]) + 1;
    $next_year = $start . "-" . $end;

    // Start Transaction
    mysqli_begin_transaction($conn);

    try {
        // --- A. RESET ADVISORY CLASSES (Important!) ---
        // This removes the adviser assignment from all sections for the new year.
        $conn->query("UPDATE sections SET adviser_id = NULL");

        // --- B. ARCHIVE TEACHER ASSIGNMENTS ---
        // We assume you have an 'is_archived' column based on your code.
        // This effectively "clears" the schedule for the new year.
        $conn->query("UPDATE teacher_assignments SET is_archived = 1 WHERE school_year = '$current_year'");

        // --- C. PROMOTE STUDENTS (Top-Down Approach) ---
        // We process highest grades first so students don't "skip" a level during the update.

        // 1. Grade 10 -> Graduated (Status changed, removed from section & grade level)
        $conn->query("UPDATE students SET status = 'Graduated', section_id = NULL, grade_level_id = NULL WHERE grade_level_id = 4 AND status = 'Enrolled'");

        // 2. Grade 9 -> Grade 10 (ID 4) & Unassign Section
        $conn->query("UPDATE students SET grade_level_id = 4, section_id = NULL WHERE grade_level_id = 3 AND status = 'Enrolled'");

        // 3. Grade 8 -> Grade 9 (ID 3) & Unassign Section
        $conn->query("UPDATE students SET grade_level_id = 3, section_id = NULL WHERE grade_level_id = 2 AND status = 'Enrolled'");

        // 4. Grade 7 -> Grade 8 (ID 2) & Unassign Section
        $conn->query("UPDATE students SET grade_level_id = 2, section_id = NULL WHERE grade_level_id = 1 AND status = 'Enrolled'");

        // --- D. UPDATE SYSTEM SETTINGS ---
        // Set the active year to the new one
        $conn->query("UPDATE system_settings SET current_school_year = '$next_year' WHERE id = 1");

        // --- E. LOG ACTIVITY ---
        logAdminAction($_SESSION['username'], 'system_rollover', "Rollover Success: $current_year -> $next_year. Reset Advisers & Promoted Students.");

        // Commit All Changes
        mysqli_commit($conn);
        
        // Update Session to reflect new year immediately
        $_SESSION['school_year'] = $next_year;

        echo json_encode(['success' => true, 'message' => "Success! Welcome to School Year $next_year."]);

    } catch (Exception $e) {
        // If anything fails, undo all changes
        mysqli_rollback($conn);
        echo json_encode(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()]);
    }
}
?>