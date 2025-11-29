<?php
session_start();
if ($_SESSION['role'] != 'teacher') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");
include("../includes/header.php");
include("navbar.php");

$assignment_id = intval($_GET['assignment_id']);

// Get students for this section
$sql = "SELECT u.id, u.username, u.full_name 
        FROM teacher_assignments ta
        JOIN sections s ON ta.section_id = s.id
        JOIN users u ON u.section_id = s.id
        WHERE ta.id = ? AND u.role='student'";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $assignment_id);
$stmt->execute();
$result = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Students</title>
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
    <div class="dashboard-container">
        <h1>📚 Students in Section</h1>

        <table class="styled-table">
            <thead>
                <tr>
                    <th>Student Number</th>
                    <th>Full Name</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php while ($row = $result->fetch_assoc()): ?>
                <tr>
                    <td><?= $row['username']; ?></td>
                    <td><?= $row['full_name']; ?></td>
                    <td><a class="btn" href="grades.php?student_id=<?= $row['id']; ?>&assignment_id=<?= $assignment_id; ?>">Enter Grades</a></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</body>
</html>
<?php include('../includes/footer.php'); ?>
