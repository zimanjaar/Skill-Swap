<?php
// Navbar Template for SkillSwap
// Expects $base_path variable
$base_path = isset($base_path) ? $base_path : '';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db.php';

$current_user = null;
$unread_count = 0;
$nav_conversations = [];
if (isLoggedIn()) {
    $current_user = getLoggedInUser($pdo);
    // Count unread messages for nav badge
    try {
        $uid = $_SESSION['user_id'];
        
        // Auto-create conversations for all accepted requests involving this user
        $auto_stmt = $pdo->prepare("
            SELECT cr.id AS request_id, cr.sender_email, cr.message AS orig_msg, cr.created_at AS orig_time, s.user_id AS owner_id, u.id AS sender_id
            FROM contact_requests cr
            JOIN skills s ON cr.skill_id = s.id
            JOIN users u ON u.email = cr.sender_email
            WHERE cr.status = 'Accepted' AND (s.user_id = :uid OR u.id = :uid)
        ");
        $auto_stmt->execute([':uid' => $uid]);
        $accepted_chats = $auto_stmt->fetchAll();
        foreach ($accepted_chats as $ac) {
            $u1 = min($ac['owner_id'], $ac['sender_id']);
            $u2 = max($ac['owner_id'], $ac['sender_id']);
            
            // Check if conversation exists
            $c_stmt = $pdo->prepare("SELECT id FROM conversations WHERE user1_id = ? AND user2_id = ?");
            $c_stmt->execute([$u1, $u2]);
            $conv = $c_stmt->fetch();
            if (!$conv) {
                $ins_stmt = $pdo->prepare("INSERT INTO conversations (user1_id, user2_id) VALUES (?, ?)");
                $ins_stmt->execute([$u1, $u2]);
                $conv_id = $pdo->lastInsertId();
            } else {
                $conv_id = $conv['id'];
            }

            // Copy original request message if not already present
            $msg_check = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND body = ? AND sender_id = ?");
            $msg_check->execute([$conv_id, $ac['orig_msg'], $ac['sender_id']]);
            if ($msg_check->fetchColumn() == 0) {
                $msg_ins = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, body, created_at) VALUES (?, ?, ?, ?)");
                $msg_ins->execute([$conv_id, $ac['sender_id'], $ac['orig_msg'], $ac['orig_time']]);
            }

            // Copy all replies from request_replies
            $replies_stmt = $pdo->prepare("SELECT * FROM request_replies WHERE request_id = ? ORDER BY created_at ASC");
            $replies_stmt->execute([$ac['request_id']]);
            $replies = $replies_stmt->fetchAll();
            foreach ($replies as $reply) {
                $reply_check = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND body = ? AND sender_id = ?");
                $reply_check->execute([$conv_id, $reply['message'], $reply['sender_user_id']]);
                if ($reply_check->fetchColumn() == 0) {
                    $msg_ins = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, body, created_at) VALUES (?, ?, ?, ?)");
                    $msg_ins->execute([$conv_id, $reply['sender_user_id'], $reply['message'], $reply['created_at']]);
                }
            }
        }

        $uc_stmt = $pdo->prepare("SELECT COUNT(*) FROM messages m
            JOIN conversations c ON c.id = m.conversation_id
            WHERE (c.user1_id = ? OR c.user2_id = ?)
              AND m.sender_id != ? AND m.is_read = 0");
        $uc_stmt->execute([$uid, $uid, $uid]);
        $unread_count = (int)$uc_stmt->fetchColumn();

        // Fetch up to 5 recent conversations for dropdown
        $conv_stmt = $pdo->prepare("
            SELECT c.id AS conv_id,
                   IF(c.user1_id = :uid1, c.user2_id, c.user1_id) AS other_id,
                   u.username AS other_username,
                   u.name AS other_name,
                   u.profile_photo AS other_photo,
                   (SELECT body FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) AS last_msg,
                   (SELECT created_at FROM messages WHERE conversation_id = c.id ORDER BY created_at DESC LIMIT 1) AS last_time,
                   (SELECT COUNT(*) FROM messages WHERE conversation_id = c.id AND sender_id != :uid2 AND is_read = 0) AS unread_msg_count
            FROM conversations c
            JOIN users u ON u.id = IF(c.user1_id = :uid3, c.user2_id, c.user1_id)
            WHERE c.user1_id = :uid4 OR c.user2_id = :uid5
            ORDER BY (SELECT COALESCE(MAX(created_at), c.created_at) FROM messages WHERE conversation_id = c.id) DESC
            LIMIT 5
        ");
        $conv_stmt->execute([
            ':uid1' => $uid,
            ':uid2' => $uid,
            ':uid3' => $uid,
            ':uid4' => $uid,
            ':uid5' => $uid
        ]);
        $nav_conversations = $conv_stmt->fetchAll();
    } catch (Exception $e) { 
        $unread_count = 0;
        $nav_conversations = [];
    }
}
?>
<nav class="navbar navbar-expand-lg navbar-custom sticky-top">
    <div class="container">
        <!-- Logo -->
        <a class="navbar-brand navbar-brand-custom d-flex align-items-center" href="<?php echo $base_path; ?>index.php">
            <img src="<?php echo $base_path; ?>assets/img/logo2.jpeg" alt="SkillSwap Logo" style="height: 75px; width: auto; object-fit: contain; border-radius:10px;">
        </a>
        
        <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        
        <div class="collapse navbar-collapse" id="navbarNav">
            <!-- Navigation Links -->
            <ul class="navbar-nav ms-lg-5 me-auto mb-2 mb-lg-0 align-items-lg-center gap-3">
                <?php if (isAdminLoggedIn()): ?>
                    <!-- Admin specific links -->
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>admin/dashboard.php">Dashboard</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>admin/users.php">Users</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>admin/skills.php">Skills</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>admin/categories.php">Categories</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>admin/requests.php">Requests</a>
                    </li>
                <?php else: ?>
                    <!-- Student / Guest links -->
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>index.php">
                            <i class="bi bi-house-door"></i> Home
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>browse-skills.php">
                            <i class="bi bi-search"></i> Browse Skills
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>about.php">
                            <i class="bi bi-info-circle"></i> About
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>contact.php">
                            <i class="bi bi-envelope"></i> Contact
                        </a>
                    </li>
                    <?php if (isLoggedIn()): ?>
                        <li class="nav-item">
                            <a class="nav-link nav-link-custom" href="<?php echo $base_path; ?>add-skill.php">
                                <i class="bi bi-plus-circle"></i> Add Skill
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link nav-link-custom position-relative" href="<?php echo $base_path; ?>messages.php">
                                <i class="bi bi-chat-dots-fill"></i> Messages
                                <?php if ($unread_count > 0): ?>
                                    <span class="badge bg-danger rounded-pill ms-1" style="font-size:0.7rem;"><?php echo $unread_count; ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                    <?php endif; ?>
                <?php endif; ?>
            </ul>

            <!-- Profile & Call to Action Controls -->
            <div class="d-flex align-items-center gap-3 ms-auto">
                <?php if (isAdminLoggedIn()): ?>
                    <!-- Admin Logout -->
                    <span class="badge bg-danger">Admin Mode</span>
                    <a href="<?php echo $base_path; ?>logout.php" class="btn btn-premium-outline py-2 px-4">Logout</a>
                <?php elseif (isLoggedIn() && $current_user): ?>
                    <!-- Logged in Student Dropdown -->
                    <div class="dropdown">
                        <a class="d-flex align-items-center gap-2 text-decoration-none dropdown-toggle text-dark" href="#" role="button" id="profileDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                            <?php 
                            $photo_src = $base_path . 'assets/uploads/' . ($current_user['profile_photo'] ? $current_user['profile_photo'] : 'default-profile.png');
                            ?>
                            <img src="<?php echo $photo_src; ?>" alt="Profile" class="avatar-nav">
                            <span class="fw-semibold d-none d-sm-inline"><?php echo htmlspecialchars($current_user['username']); ?></span>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end border-0 shadow-lg mt-3" aria-labelledby="profileDropdown" style="border-radius: 12px; min-width: 200px;">
                            <li><h6 class="dropdown-header text-muted">My Session</h6></li>
                            <li><a class="dropdown-item py-2 d-flex align-items-center justify-content-between" href="<?php echo $base_path; ?>messages.php"><span><i class="bi bi-chat-dots-fill me-2"></i> Messages & Dashboard</span><?php if ($unread_count > 0): ?><span class="badge bg-danger rounded-pill"><?php echo $unread_count; ?></span><?php endif; ?></a></li>
                            <li><a class="dropdown-item py-2" href="<?php echo $base_path; ?>profile.php?id=<?php echo $current_user['id']; ?>"><i class="bi bi-person me-2"></i> My Profile</a></li>
                            <li><a class="dropdown-item py-2" href="<?php echo $base_path; ?>edit-profile.php"><i class="bi bi-gear me-2"></i> Edit Settings</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item py-2 text-danger" href="<?php echo $base_path; ?>logout.php"><i class="bi bi-box-arrow-right me-2"></i> Log Out</a></li>
                        </ul>
                    </div>
                <?php else: ?>
                    <!-- Guest Actions -->
                    <a href="<?php echo $base_path; ?>login.php" class="btn btn-premium-outline py-2 px-4">Log In</a>
                    <a href="<?php echo $base_path; ?>register.php" class="btn btn-premium py-2 px-4">Sign Up</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>
