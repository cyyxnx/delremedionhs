<?php
include("../config/db.php");

// Fetch all subjects (no grade level filtering)
$result = mysqli_query($conn, "SELECT id, name FROM subjects ORDER BY name ASC");

// Output as <option> elements
echo '<option value="">-- Select Subject --</option>';
while ($row = mysqli_fetch_assoc($result)) {
    echo '<option value="'.$row['id'].'">'.htmlspecialchars($row['name']).'</option>';
}
