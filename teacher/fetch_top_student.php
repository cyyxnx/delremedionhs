<?php
include("../config/db.php");
session_start();

$teacher_id = intval($_SESSION['user_id']); // logged-in teacher
$subject_id = isset($_POST['subject_id']) ? intval($_POST['subject_id']) : 0;

// Get highest grade per subject
$query = "
    SELECT g.subject_name, g.student_name, g.section_name, g.grade
    FROM grades g
    INNER JOIN (
        SELECT subject_id, MAX(grade) AS max_grade
        FROM grades
        WHERE teacher_id = '$teacher_id' AND status = 'approved'
";

if ($subject_id > 0) {
    $query .= " AND subject_id = '$subject_id'";
}

$query .= "
        GROUP BY subject_id
    ) top_grades
    ON g.subject_id = top_grades.subject_id
    AND g.grade = top_grades.max_grade
    WHERE g.teacher_id = '$teacher_id' AND g.status = 'approved'
";

if ($subject_id > 0) {
    $query .= " AND g.subject_id = '$subject_id'";
}

$query .= " ORDER BY g.subject_name, g.grade DESC";

$result = mysqli_query($conn, $query);

$students = [];
if ($result && mysqli_num_rows($result) > 0) {
    while ($row = mysqli_fetch_assoc($result)) {
        $students[] = [
            "name" => $row["student_name"],
            "grade" => $row["grade"],
            "section" => $row["section_name"],
            "subject" => $row["subject_name"]
        ];
    }
}

echo json_encode($students); // JSON array for front end
?>
