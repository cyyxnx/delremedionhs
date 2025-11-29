<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'admin') {
    header("Location: ../login.php");
    exit;
}
include("../config/db.php");
include "../includes/admin_log.php";

if (!isset($_GET['id'])) {
    header("Location: sections.php");
    exit;
}

$id = intval($_GET['id']);

// Fetch section details
$stmt = $conn->prepare("SELECT * FROM sections WHERE id = ?");
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows == 0) {
    $_SESSION['flash_message'] = 'Section not found.';
    $_SESSION['flash_type'] = 'danger';
    header("Location: sections.php");
    exit;
}

$section = $result->fetch_assoc();

// Update section
if (isset($_POST['update_section'])) {
    $name = trim($_POST['name']);
    $grade_level_id = intval($_POST['grade_level_id']);
    $is_special = isset($_POST['is_special']) ? 1 : 0;

    $update_stmt = $conn->prepare("UPDATE sections SET name = ?, grade_level_id = ?, is_special = ? WHERE id = ?");
    $update_stmt->bind_param("siii", $name, $grade_level_id, $is_special, $id);

    if ($update_stmt->execute()) {

        // -------------------------------
        // 🔥 NEW: Log the admin activity
        // -------------------------------
        $admin_username = $_SESSION['username']; 
        $action_type = "update_section";
        $description = "Updated section '{$section['name']}' to '{$name}' (Grade Level ID: $grade_level_id, Special: $is_special)";
        
        logAdminAction($admin_username, $action_type, $description);
        // -------------------------------

        $_SESSION['flash_message'] = 'Section updated successfully.';
        $_SESSION['flash_type'] = 'success';
    } else {
        $_SESSION['flash_message'] = 'Error updating section.';
        $_SESSION['flash_type'] = 'danger';
    }
    header("Location: sections.php");
    exit;
}

$grade_levels = mysqli_query($conn, "SELECT * FROM grade_levels ORDER BY id ASC");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Edit Section</title>
    <style>
        body { font-family: Arial, sans-serif; background: #f0f2f5; padding: 40px; }
        .container { background: white; border-radius: 10px; padding: 30px; max-width: 500px; margin: 0 auto; box-shadow: 0 2px 6px rgba(0,0,0,0.1); }
        h2 { color: #2c3e50; margin-bottom: 20px; text-align: center; }
        label { display: block; margin-top: 10px; font-weight: 500; color: #333; }
        input, select { width: 100%; padding: 10px; margin-top: 5px; border: 1px solid #ccc; border-radius: 5px; }
        .checkbox { margin-top: 10px; }
        .btn { padding: 10px 20px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
        .btn-primary { background: #16a085; color: white; }
        .btn-primary:hover { background: #138f75; }
        .btn-back { background: #95a5a6; color: white; margin-right: 10px; }
        .btn-back:hover { background: #7f8c8d; }
    </style>
</head>
<body>
    <div class="container">
        <h2>Edit Section</h2>
        <form method="POST">
            <label>Section Name</label>
            <input type="text" name="name" value="<?= htmlspecialchars($section['name']) ?>" required>

            <label>Grade Level</label>
            <select name="grade_level_id" required>
                <?php while ($g = mysqli_fetch_assoc($grade_levels)): ?>
                    <option value="<?= $g['id'] ?>" <?= ($g['id'] == $section['grade_level_id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($g['name']) ?>
                    </option>
                <?php endwhile; ?>
            </select>

            <div class="checkbox">
                <label>
                    <input type="checkbox" name="is_special" value="1" <?= $section['is_special'] ? 'checked' : '' ?>> Special Section
                </label>
            </div>

            <div style="margin-top: 20px;">
                <button type="submit" name="update_section" class="btn btn-primary">Save Changes</button>
                <a href="sections.php" class="btn btn-back">Cancel</a>
            </div>
        </form>
    </div>
</body>
</html>
