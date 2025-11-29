<?php
include("../config/db.php");

// Fetch the lowest grade per section
$query = "
    SELECT 
        s.section_id,
        MIN(g.grade) AS lowest_grade
    FROM grades g
    INNER JOIN students s ON g.student_id = s.id
    GROUP BY s.section_id
";

$result = mysqli_query($conn, $query);

$data = [];
while ($row = mysqli_fetch_assoc($result)) {
    $data[] = $row;
}

echo json_encode($data);
?>
