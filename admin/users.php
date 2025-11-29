<?php
include("../config/db.php");
include("../includes/header.php");
include("navbar.php");

// Add User
if (isset($_POST['add_user'])) {
    $username = mysqli_real_escape_string($conn, $_POST['username']);
    $password = password_hash($_POST['password'], PASSWORD_BCRYPT);
    $role = mysqli_real_escape_string($conn, $_POST['role']);

    $check = mysqli_query($conn, "SELECT * FROM users WHERE username='$username'");
    if (mysqli_num_rows($check) == 0) {
    // Insert user
    mysqli_query($conn, "INSERT INTO users (username, password, role) VALUES ('$username', '$password', '$role')");

    // Get inserted user id
    $user_id = mysqli_insert_id($conn);

    // Insert into role-specific tables
    if ($role == "teacher") {
        mysqli_query($conn, "INSERT INTO teachers (user_id, name) VALUES ($user_id, '$username')");
    } elseif ($role == "student") {
        // Temporary: put them in Grade 7, Section 1 until admin assigns real ones
        mysqli_query($conn, "INSERT INTO students (user_id, name, grade_level_id, section_id) VALUES ($user_id, '$username', 1, 1)");
    }
}

    header("Location: users.php");
    exit();
}

// Delete User
if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    mysqli_query($conn, "DELETE FROM users WHERE id=$id");
    // thanks to foreign key ON DELETE CASCADE, teacher/student rows will auto-delete
    header("Location: users.php");
    exit();
}
?>

<div class="container-fluid">
    <h1 class="mt-4">Manage Users</h1>

    <!-- Add User -->
    <div class="card mb-4">
        <div class="card-header">Add New User</div>
        <div class="card-body">
            <form method="POST">
                <div class="form-group">
                    <label>Username</label>
                    <input type="text" name="username" class="form-control" required>
                </div>
                <div class="form-group">
                    <label>Password</label>
                    <input type="password" name="password" class="form-control" required>
                </div>
                <div class="form-group">
                    <label>Role</label>
                    <select name="role" class="form-control" required>
                        <option value="">-- Select Role --</option>
                        <option value="admin">Admin</option>
                        <option value="teacher">Teacher</option>
                        <option value="student">Student</option>
                    </select>
                </div>
                <button type="submit" name="add_user" class="btn btn-primary">Add</button>
            </form>
        </div>
    </div>

    <!-- Users Table -->
    <div class="card mb-4">
        <div class="card-header">List of Users</div>
        <div class="card-body">
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Role</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $result = mysqli_query($conn, "SELECT * FROM users ORDER BY id ASC");
                while ($row = mysqli_fetch_assoc($result)) {
                    echo "<tr>
                        <td>{$row['id']}</td>
                        <td>{$row['username']}</td>
                        <td>{$row['role']}</td>
                        <td>
                            <a href='users.php?delete={$row['id']}' class='btn btn-sm btn-danger' onclick='return confirm(\"Delete this user?\")'>Delete</a>
                        </td>
                    </tr>";
                }
                ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include('../includes/footer.php'); ?>
