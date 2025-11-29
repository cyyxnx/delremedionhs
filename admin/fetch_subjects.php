<?php
include("../config/db.php");

if (isset($_POST['grade_id'])) {
    $grade_id = intval($_POST['grade_id']);

    $subjects = mysqli_query($conn, "SELECT * FROM subjects WHERE grade_level_id=$grade_id ORDER BY name ASC");

    echo '<option value="">-- Select Subject --</option>';
    while ($sub = mysqli_fetch_assoc($subjects)) {
        echo "<option value='{$sub['id']}'>{$sub['name']}</option>";
    }
}
?>
