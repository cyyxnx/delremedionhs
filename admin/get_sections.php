<?php
include("../config/db.php");

if (isset($_GET['grade_level_id'])) {
    $grade_id = intval($_GET['grade_level_id']);

    $query = "SELECT id, name FROM sections WHERE grade_level_id = $grade_id ORDER BY name ASC";
    $result = mysqli_query($conn, $query);

    if (!$result) {
        echo "<option disabled>Query Error: " . mysqli_error($conn) . "</option>";
        exit;
    }

    if (mysqli_num_rows($result) > 0) {
        while ($row = mysqli_fetch_assoc($result)) {
            echo "<option value='{$row['id']}'>{$row['name']}</option>";
        }
    } else {
        echo "<option disabled>No sections available</option>";
    }
}
?>
