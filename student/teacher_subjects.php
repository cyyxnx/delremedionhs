<?php
session_start();
if ($_SESSION['role'] != 'student') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");

if (!isset($_GET['teacher_id']) || !isset($_GET['section_id'])) {
    die("⚠ Invalid request.");
}

$teacher_id = $_GET['teacher_id'];
$section_id = $_GET['section_id'];

// Get teacher info
$teacherQuery = "SELECT first_name, last_name FROM teachers WHERE id = '$teacher_id'";
$teacherResult = mysqli_query($conn, $teacherQuery);
$teacher = mysqli_fetch_assoc($teacherResult);

// Get subjects handled by this teacher in the student's section
$query = "
    SELECT subjects.name AS subject_name
    FROM teacher_assignments
    INNER JOIN subjects ON teacher_assignments.subject_id = subjects.id
    WHERE teacher_assignments.teacher_id = '$teacher_id'
      AND teacher_assignments.section_id = '$section_id'
";
$result = mysqli_query($conn, $query);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Teacher Subjects</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        h2 { color: #333; }
        ul { list-style-type: none; padding: 0; }
        li { padding: 8px; background: #f9f9f9; margin-bottom: 5px; border: 1px solid #ccc; border-radius: 5px; }
        a { text-decoration: none; color: #007bff; }
    </style>
</head>
<body>
    <h2>📘 Subjects handled by <?php echo $teacher['first_name'] . " " . $teacher['last_name']; ?></h2>

    <ul>
        <?php if (mysqli_num_rows($result) > 0) { ?>
            <?php while ($row = mysqli_fetch_assoc($result)) { ?>
                <li><?php echo $row['subject_name']; ?></li>
            <?php } ?>
        <?php } else { ?>
            <li>No subjects assigned to this teacher in your section.</li>
        <?php } ?>
    </ul>

    <a href="my_teacher.php">⬅ Back to My Teachers</a>
            <a href="dashboard.php" class="back-btn">Back to Dashboard</a>
</body>
</html>
