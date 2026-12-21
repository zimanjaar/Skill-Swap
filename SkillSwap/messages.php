<?php
$page_title = "Messages & Dashboard";
require_once 'includes/db.php';
require_once 'includes/auth.php';
requireLogin();
$user = getLoggedInUser($pdo);

// ── Handle POST Actions (from original dashboard) ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Action: Delete own skill
    if (isset($_POST['action']) && $_POST['action'] === 'delete_skill') {
        $skill_id = (int)$_POST['skill_id'];
        try {
            $check_stmt = $pdo->prepare("SELECT COUNT(*) FROM skills WHERE id = ? AND user_id = ?");
            $check_stmt->execute([$skill_id, $user['id']]);
            if ($check_stmt->fetchColumn() > 0) {
                $delete_stmt = $pdo->prepare("DELETE FROM skills WHERE id = ?");
                $delete_stmt->execute([$skill_id]);
                setFlashMessage('success', 'Skill listing deleted successfully.');
            } else {
                setFlashMessage('danger', 'Unauthorized operation. You cannot delete this skill.');
            }
        } catch (PDOException $e) {
            setFlashMessage('danger', 'Error executing delete: ' . htmlspecialchars($e->getMessage()));
        }
        header("Location: messages.php?tab=skills");
        exit;
    }

    // Action: Update received swap request status
    if (isset($_POST['action']) && $_POST['action'] === 'update_request') {
        $request_id = (int)$_POST['request_id'];
        $new_status = sanitize($_POST['status']);
        if (in_array($new_status, ['Accepted', 'Declined'])) {
            try {
                $check_stmt = $pdo->prepare("SELECT COUNT(*) FROM contact_requests cr
                                             JOIN skills s ON cr.skill_id = s.id
                                             WHERE cr.id = ? AND s.user_id = ?");
                $check_stmt->execute([$request_id, $user['id']]);
                if ($check_stmt->fetchColumn() > 0) {
                    $update_stmt = $pdo->prepare("UPDATE contact_requests SET status = ? WHERE id = ?");
                    $update_stmt->execute([$new_status, $request_id]);
                    setFlashMessage('success', 'Request status updated to ' . $new_status . '.');
                } else {
                    setFlashMessage('danger', 'Unauthorized operation.');
                }
            } catch (PDOException $e) {
                setFlashMessage('danger', 'Error updating status: ' . htmlspecialchars($e->getMessage()));
            }
        }
        header("Location: messages.php?tab=received");
        exit;
    }

    // Action: Send a reply to a swap request
    if (isset($_POST['action']) && $_POST['action'] === 'send_reply') {
        $request_id = (int)$_POST['request_id'];
        $reply_msg  = trim($_POST['reply_message']);
        $redirect_tab = isset($_POST['redirect_tab']) ? sanitize($_POST['redirect_tab']) : 'received';
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM contact_requests cr
                JOIN skills s ON cr.skill_id = s.id
                WHERE cr.id = ? AND cr.status = 'Accepted' AND (cr.sender_email = ? OR s.user_id = ?)");
            $stmt->execute([$request_id, $user['email'], $user['id']]);
            if ((int)$stmt->fetchColumn() === 0) {
                setFlashMessage('danger', 'You can only chat after a skill swap request has been accepted.');
            } else if (!empty($reply_msg)) {
                $stmt = $pdo->prepare("INSERT INTO request_replies (request_id, sender_user_id, message) VALUES (?, ?, ?)");
                $stmt->execute([$request_id, $user['id'], $reply_msg]);
                setFlashMessage('success', 'Reply sent successfully!');
            }
        } catch (PDOException $e) {
            setFlashMessage('danger', 'Failed to send reply.');
        }
        header("Location: messages.php?tab=" . $redirect_tab);
        exit;
    }
}

// ── 1. Fetch all accepted connections or existing conversations ───────────
$stmt = $pdo->prepare("
    SELECT DISTINCT
        u.id        AS other_id,
        u.name      AS other_name,
        u.username  AS other_username,
        u.profile_photo AS other_photo,
        u.university AS other_uni
    FROM users u
    WHERE u.id IN (
        SELECT DISTINCT u2.id
        FROM contact_requests cr
        JOIN skills s ON cr.skill_id = s.id
        JOIN users u2 ON (
            CASE
                WHEN s.user_id = :me1 THEN u2.email = cr.sender_email
                ELSE u2.id = s.user_id
            END
        )
        WHERE cr.status = 'Accepted'
          AND (s.user_id = :me2 OR cr.sender_email = :email1)
          AND u2.id != :me3

        UNION

        SELECT IF(user1_id = :me4, user2_id, user1_id) AS other_id
        FROM conversations
        WHERE user1_id = :me5 OR user2_id = :me6
    )
");
$stmt->execute([
    ':me1'    => $user['id'],
    ':me2'    => $user['id'],
    ':me3'    => $user['id'],
    ':email1' => $user['email'],
    ':me4'    => $user['id'],
    ':me5'    => $user['id'],
    ':me6'    => $user['id']
]);
$connections = $stmt->fetchAll(PDO::FETCH_ASSOC);

// For each connection, get conversation data (last msg, unread, time)
$chat_data = [];
foreach ($connections as $conn) {
    $other_id = $conn['other_id'];
    $u1 = min($user['id'], $other_id);
    $u2 = max($user['id'], $other_id);

    $cs = $pdo->prepare("SELECT id FROM conversations WHERE user1_id = ? AND user2_id = ?");
    $cs->execute([$u1, $u2]);
    $conv = $cs->fetch(PDO::FETCH_ASSOC);
    $conv_id = $conv ? $conv['id'] : null;

    $last_msg   = null;
    $last_time  = null;
    $unread     = 0;

    if ($conv_id) {
        $ms = $pdo->prepare("SELECT body, created_at FROM messages WHERE conversation_id = ? ORDER BY created_at DESC LIMIT 1");
        $ms->execute([$conv_id]);
        $last = $ms->fetch(PDO::FETCH_ASSOC);
        if ($last) {
            $last_msg  = $last['body'];
            $last_time = $last['created_at'];
        }
        $us = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id = ? AND sender_id != ? AND is_read = 0");
        $us->execute([$conv_id, $user['id']]);
        $unread = (int)$us->fetchColumn();
    }

    $chat_data[] = array_merge($conn, [
        'last_msg'  => $last_msg,
        'last_time' => $last_time,
        'unread'    => $unread,
    ]);
}

// Sort: conversations with messages first (by time), then no messages
usort($chat_data, function($a, $b) {
    if ($a['last_time'] && $b['last_time']) return strtotime($b['last_time']) - strtotime($a['last_time']);
    if ($a['last_time']) return -1;
    if ($b['last_time']) return 1;
    return 0;
});

// ── 2. Fetch Dashboard stats & lists ───────────────────────────────────────
$skills_added = 0;
$requests_received = 0;
$my_skills = [];
$received_requests = [];
$sent_requests = [];
$replies_by_request = [];

try {
    // 1. My Skills Count
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM skills WHERE user_id = ?");
    $stmt->execute([$user['id']]);
    $skills_added = $stmt->fetchColumn();

    // 2. Received Requests Count
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM contact_requests cr
                           JOIN skills s ON cr.skill_id = s.id
                           WHERE s.user_id = ?");
    $stmt->execute([$user['id']]);
    $requests_received = $stmt->fetchColumn();

    // 3. Fetch My Skills list
    $stmt = $pdo->prepare("SELECT s.*, c.name as category_name 
                           FROM skills s
                           JOIN categories c ON s.category_id = c.id
                           WHERE s.user_id = ? 
                           ORDER BY s.created_at DESC");
    $stmt->execute([$user['id']]);
    $my_skills = $stmt->fetchAll();

    // 4. Fetch Received Inquiries list
    $stmt = $pdo->prepare("SELECT cr.*, s.title as skill_title, s.user_id as skill_owner_id, u.id as sender_user_id
                           FROM contact_requests cr
                           JOIN skills s ON cr.skill_id = s.id
                           LEFT JOIN users u ON cr.sender_email = u.email
                           WHERE s.user_id = ?
                           ORDER BY cr.created_at DESC");
    $stmt->execute([$user['id']]);
    $received_requests = $stmt->fetchAll();

    // 5. Fetch Sent Requests
    $stmt = $pdo->prepare("SELECT cr.*, s.title as skill_title, u.name as skill_owner_name, s.user_id as skill_owner_id
                           FROM contact_requests cr
                           JOIN skills s ON cr.skill_id = s.id
                           JOIN users u ON s.user_id = u.id
                           WHERE cr.sender_email = ?
                           ORDER BY cr.created_at DESC");
    $stmt->execute([$user['email']]);
    $sent_requests = $stmt->fetchAll();

    // 6. Fetch replies
    $all_request_ids = array_merge(
        array_column($received_requests, 'id'),
        array_column($sent_requests, 'id')
    );
    if (!empty($all_request_ids)) {
        $placeholders = implode(',', array_fill(0, count($all_request_ids), '?'));
        $stmt = $pdo->prepare("SELECT rr.*, u.name as replier_name, u.id as replier_id
                               FROM request_replies rr
                               JOIN users u ON rr.sender_user_id = u.id
                               WHERE rr.request_id IN ($placeholders)
                               ORDER BY rr.created_at ASC");
        $stmt->execute($all_request_ids);
        foreach ($stmt->fetchAll() as $reply) {
            $replies_by_request[$reply['request_id']][] = $reply;
        }
    }
} catch (PDOException $e) {
    // Silence/Handle error
}

require_once 'includes/header.php';
require_once 'includes/navbar.php';
?>

<style>
/* ── Dashboard & Messages Style Integration ── */
.msg-dashboard-wrap { max-width: 1200px; margin: 2.5rem auto; padding: 0 1rem; }
.msg-card { background: #fff; border-radius: 20px; box-shadow: 0 4px 32px rgba(79,70,229,.10); overflow: hidden; }
.msg-card-header { padding: 1.4rem 1.8rem; border-bottom: 1.5px solid #f1f5f9; display: flex; align-items: center; justify-content: space-between; }
.msg-card-header h4 { font-weight: 800; font-size: 1.2rem; color: #0f172a; margin: 0; }

.nav-tabs-premium {
    border-bottom: 1.5px solid #f1f5f9;
    padding: 0 1.8rem;
    background: #fafbfe;
}
.nav-tabs-premium .nav-link {
    border: none;
    color: #64748b;
    font-weight: 600;
    padding: 1rem 1.2rem;
    border-bottom: 3px solid transparent;
    transition: color 0.15s, border-color 0.15s;
    border-radius: 0;
}
.nav-tabs-premium .nav-link:hover {
    color: #4f46e5;
    border-bottom-color: #e2e8f0;
}
.nav-tabs-premium .nav-link.active {
    color: #4f46e5;
    background: transparent;
    border-bottom-color: #4f46e5;
}

.conn-list { padding: 0.5rem 0; }
.conn-item {
    display: flex;
    align-items: center;
    gap: 1rem;
    padding: 0.95rem 1.8rem;
    text-decoration: none;
    color: inherit;
    border-left: 3px solid transparent;
    transition: background .15s, border-color .15s;
    position: relative;
}
.conn-item:hover { background: #f0f4ff; border-left-color: #4f46e5; }
.conn-item.has-unread { background: #eef3ff; border-left-color: #4f46e5; }

.conn-avatar {
    width: 52px; height: 52px;
    border-radius: 50%;
    object-fit: cover;
    flex-shrink: 0;
    border: 2px solid #e2e8f0;
}
.conn-avatar-placeholder {
    width: 52px; height: 52px;
    border-radius: 50%;
    background: linear-gradient(135deg,#4f46e5,#06b6d4);
    display: flex; align-items: center; justify-content: center;
    font-size: 1.25rem; font-weight: 700; color: #fff;
    flex-shrink: 0;
}
.conn-info { flex: 1; min-width: 0; }
.conn-name { font-weight: 700; font-size: 0.95rem; color: #0f172a; }
.conn-name.unread-name { color: #4f46e5; }
.conn-uni  { font-size: 0.75rem; color: #94a3b8; margin-top: 1px; }
.conn-last { font-size: 0.82rem; color: #64748b; margin-top: 4px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 340px; }
.conn-last.no-msg { color: #a5b4fc; font-style: italic; }

.conn-meta { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; flex-shrink: 0; }
.conn-time { font-size: 0.72rem; color: #94a3b8; white-space: nowrap; }
.unread-dot {
    background: #4f46e5; color: #fff;
    border-radius: 999px; font-size: 0.68rem;
    font-weight: 700; min-width: 20px; height: 20px;
    display: inline-flex; align-items: center; justify-content: center;
    padding: 0 5px;
}
.conn-divider { margin: 0 1.8rem; border: none; border-top: 1px solid #f1f5f9; }

.empty-state { text-align: center; padding: 3.5rem 2rem; }
.empty-state .empty-icon { font-size: 3.5rem; color: #c7d2fe; }
.empty-state h5 { font-weight: 800; margin-top: 1rem; color: #1e293b; }
.empty-state p  { color: #64748b; font-size: 0.9rem; }
</style>

<div class="msg-dashboard-wrap">
    
    <!-- Flash Messages -->
    <?php displayFlashMessage(); ?>

    <!-- User Profile Banner (integrated from dashboard) -->
    <div class="card card-premium p-4 p-md-5 bg-white shadow-sm mb-4">
        <div class="row align-items-center g-4">
            <div class="col-md-2 text-center text-md-start">
                <div class="avatar-wrapper">
                    <img src="assets/uploads/<?php echo htmlspecialchars($user['profile_photo'] ? $user['profile_photo'] : 'default-profile.png'); ?>" alt="Student Photo" class="avatar-profile shadow-md" style="width: 100px; height: 100px; border-radius: 50%; object-fit: cover;">
                </div>
            </div>
            <div class="col-md-7 text-center text-md-start">
                <h1 class="fw-bold mb-1">Hello, <?php echo htmlspecialchars($user['name']); ?>!</h1>
                <p class="text-primary fw-semibold mb-2" style="font-size: 0.95rem;">
                    <i class="bi bi-building"></i> <?php echo htmlspecialchars($user['university'] ? $user['university'] : 'University Not Set'); ?> &middot; 
                    <span class="text-muted"><?php echo htmlspecialchars($user['department'] ? $user['department'] : 'Department Not Set'); ?></span>
                </p>
                <p class="text-muted small mb-0 leading-relaxed"><?php echo htmlspecialchars($user['bio'] ? $user['bio'] : "You haven't written a bio description yet. Add one to help classmates find you!"); ?></p>
            </div>
            <div class="col-md-3 text-center text-md-end d-flex flex-column gap-2">
                <a href="add-skill.php" class="btn btn-premium py-2 px-4 w-100 text-center"><i class="bi bi-plus-circle me-1"></i> Add New Skill</a>
                <a href="edit-profile.php" class="btn btn-premium-outline py-2 px-3 w-100 text-center"><i class="bi bi-pencil-square me-1"></i> Edit Profile</a>
            </div>
        </div>
    </div>

    <!-- Quick Stats Row (integrated from dashboard) -->
    <div class="row g-4 mb-4">
        <div class="col-md-4">
            <div class="card card-premium p-3 text-center bg-white shadow-sm border-start border-4 border-primary">
                <div class="text-primary fs-2 mb-1"><i class="bi bi-journals"></i></div>
                <h5 class="text-muted small fw-bold text-uppercase mb-1">Skills Listed</h5>
                <h3 class="fw-extrabold text-dark mb-0"><?php echo $skills_added; ?></h3>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="card card-premium p-3 text-center bg-white shadow-sm border-start border-4 border-secondary">
                <div class="text-secondary-color fs-2 mb-1"><i class="bi bi-chat-left-dots"></i></div>
                <h5 class="text-muted small fw-bold text-uppercase mb-1">Requests Received</h5>
                <h3 class="fw-extrabold text-dark mb-0"><?php echo $requests_received; ?></h3>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card card-premium p-3 text-center bg-white shadow-sm border-start border-4 border-success">
                <div class="text-success fs-2 mb-1"><i class="bi bi-chat-dots-fill"></i></div>
                <h5 class="text-muted small fw-bold text-uppercase mb-1">Active Chats</h5>
                <h3 class="fw-extrabold text-success mb-0"><?php echo count($chat_data); ?></h3>
            </div>
        </div>
    </div>

    <!-- Tabbed messages and dashboard contents -->
    <div class="msg-card">
        <!-- Navigation Tabs -->
        <ul class="nav nav-tabs nav-tabs-premium" id="messagesDashboardTab" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="inbox-tab" data-bs-toggle="tab" data-bs-target="#inbox" type="button" role="tab" aria-controls="inbox" aria-selected="true">
                    <i class="bi bi-chat-dots-fill me-1"></i> Inbox (<?php echo count($chat_data); ?>)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="skills-tab" data-bs-toggle="tab" data-bs-target="#skills" type="button" role="tab" aria-controls="skills" aria-selected="false">
                    <i class="bi bi-list-stars me-1"></i> My Skills
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="received-tab" data-bs-toggle="tab" data-bs-target="#received" type="button" role="tab" aria-controls="received" aria-selected="false">
                    <i class="bi bi-inbox me-1"></i> Received Requests (<?php echo count($received_requests); ?>)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="sent-tab" data-bs-toggle="tab" data-bs-target="#sent" type="button" role="tab" aria-controls="sent" aria-selected="false">
                    <i class="bi bi-send me-1"></i> Sent Requests (<?php echo count($sent_requests); ?>)
                </button>
            </li>
        </ul>

        <!-- Tab Content -->
        <div class="tab-content" id="messagesDashboardTabContent">
            
            <!-- ── TAB 1: Inbox / Chat connections ── -->
            <div class="tab-pane fade show active p-3" id="inbox" role="tabpanel" aria-labelledby="inbox-tab">
                <?php if (empty($chat_data)): ?>
                    <div class="empty-state">
                        <div class="empty-icon"><i class="bi bi-people"></i></div>
                        <h5>No active chats yet</h5>
                        <p>Browse skills and send a swap request.<br>Once accepted, your connections will appear here.</p>
                        <a href="browse-skills.php" class="btn btn-primary mt-2 rounded-pill px-4">
                            <i class="bi bi-search me-1"></i> Browse Skills
                        </a>
                    </div>
                <?php else: ?>
                    <div class="conn-list">
                        <?php foreach ($chat_data as $i => $c): ?>
                            <?php
                                $photo = $c['other_photo'] ? 'assets/uploads/' . htmlspecialchars($c['other_photo']) : null;
                                $initial = strtoupper(substr($c['other_name'], 0, 1));
                                $has_unread = $c['unread'] > 0;
                            ?>
                            <a href="chat.php?with=<?php echo $c['other_id']; ?>" class="conn-item <?php echo $has_unread ? 'has-unread' : ''; ?>">
                                <?php if ($photo): ?>
                                    <img src="<?php echo $photo; ?>" class="conn-avatar" alt="<?php echo htmlspecialchars($c['other_name']); ?>">
                                <?php else: ?>
                                    <div class="conn-avatar-placeholder"><?php echo $initial; ?></div>
                                <?php endif; ?>

                                <div class="conn-info">
                                    <div class="conn-name <?php echo $has_unread ? 'unread-name' : ''; ?>">
                                        <?php echo htmlspecialchars($c['other_name']); ?>
                                    </div>
                                    <?php if ($c['other_uni']): ?>
                                        <div class="conn-uni">
                                            <i class="bi bi-building me-1"></i><?php echo htmlspecialchars($c['other_uni']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="conn-last <?php echo !$c['last_msg'] ? 'no-msg' : ''; ?>">
                                        <?php if ($c['last_msg']): ?>
                                            <?php echo htmlspecialchars(substr($c['last_msg'], 0, 60)) . (strlen($c['last_msg']) > 60 ? '…' : ''); ?>
                                        <?php else: ?>
                                            <i class="bi bi-chat-right me-1"></i>Start a conversation
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="conn-meta">
                                    <?php if ($c['last_time']): ?>
                                        <span class="conn-time"><?php echo date('M d', strtotime($c['last_time'])); ?></span>
                                    <?php endif; ?>
                                    <?php if ($has_unread): ?>
                                        <span class="unread-dot"><?php echo $c['unread']; ?></span>
                                    <?php endif; ?>
                                </div>
                            </a>
                            <?php if ($i < count($chat_data) - 1): ?>
                                <hr class="conn-divider">
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ── TAB 2: My Skills ── -->
            <div class="tab-pane fade p-4" id="skills" role="tabpanel" aria-labelledby="skills-tab">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <h5 class="fw-bold mb-0 text-dark"><i class="bi bi-list-stars text-primary me-2"></i>Skills I Can Teach</h5>
                    <a href="add-skill.php" class="btn btn-sm btn-premium"><i class="bi bi-plus-circle me-1"></i> Add Skill</a>
                </div>

                <?php if (empty($my_skills)): ?>
                    <div class="text-center py-5">
                        <div class="fs-1 text-muted"><i class="bi bi-file-earmark-plus"></i></div>
                        <p class="text-muted mt-3">You haven't listed any skills yet. Let people know what you can teach!</p>
                        <a href="add-skill.php" class="btn btn-sm btn-premium mt-2">Create First Listing</a>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Skill</th>
                                    <th>Category</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($my_skills as $skill): ?>
                                    <tr>
                                        <td>
                                            <div class="fw-bold text-dark"><?php echo htmlspecialchars($skill['title']); ?></div>
                                            <span class="badge badge-custom badge-level-<?php echo strtolower($skill['level']); ?>"><?php echo htmlspecialchars($skill['level']); ?></span>
                                        </td>
                                        <td>
                                            <span class="small text-muted"><?php echo htmlspecialchars($skill['category_name']); ?></span>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-flex gap-2 justify-content-end">
                                                <a href="add-skill.php?id=<?php echo $skill['id']; ?>" class="btn btn-sm btn-outline-primary" title="Edit"><i class="bi bi-pencil"></i></a>
                                                <form action="messages.php" method="POST" class="d-inline">
                                                    <input type="hidden" name="action" value="delete_skill">
                                                    <input type="hidden" name="skill_id" value="<?php echo $skill['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger btn-confirm-delete" data-confirm-message="Are you sure you want to delete this skill listing? This action is permanent." title="Delete"><i class="bi bi-trash"></i></button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ── TAB 3: Received Requests ── -->
            <div class="tab-pane fade p-4" id="received" role="tabpanel" aria-labelledby="received-tab">
                <h5 class="fw-bold mb-4 text-dark"><i class="bi bi-inbox text-secondary me-2"></i>Swap Requests Received</h5>
                
                <?php if (empty($received_requests)): ?>
                    <div class="text-center py-5">
                        <div class="fs-1 text-muted"><i class="bi bi-envelope-open"></i></div>
                        <p class="text-muted mt-3">No swap requests received yet. Listings are public, so keep an eye out!</p>
                    </div>
                <?php else: ?>
                    <div class="accordion" id="requestsAccordion">
                        <?php foreach ($received_requests as $index => $req): ?>
                            <div class="accordion-item mb-3 border rounded shadow-sm overflow-hidden">
                                <h2 class="accordion-header" id="heading<?php echo $index; ?>">
                                    <button class="accordion-button collapsed bg-light text-dark py-3" type="button" data-bs-toggle="collapse" data-bs-target="#collapse<?php echo $index; ?>" aria-expanded="false" aria-controls="collapse<?php echo $index; ?>">
                                        <div class="w-100 d-flex justify-content-between align-items-center pe-3">
                                            <div>
                                                <div class="fw-bold" style="font-size: 0.95rem;"><?php echo htmlspecialchars($req['sender_name']); ?></div>
                                                <small class="text-muted text-truncate d-inline-block" style="max-width: 250px;">For: <?php echo htmlspecialchars($req['skill_title']); ?></small>
                                            </div>
                                            <div>
                                                <?php if ($req['status'] === 'Pending'): ?>
                                                    <span class="badge bg-warning text-dark">Pending</span>
                                                <?php elseif ($req['status'] === 'Accepted'): ?>
                                                    <span class="badge bg-success me-2">Accepted</span>
                                                    <a href="chat.php?with=<?php echo $req['sender_user_id'] ? $req['sender_user_id'] : $req['skill_owner_id']; ?>" class="btn btn-sm btn-primary py-1 px-2" onclick="event.stopPropagation();" style="font-size: 0.75rem;"><i class="bi bi-chat-dots-fill me-1"></i> Message</a>
                                                <?php else: ?>
                                                    <span class="badge bg-danger">Declined</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </button>
                                </h2>
                                <div id="collapse<?php echo $index; ?>" class="accordion-collapse collapse" aria-labelledby="heading<?php echo $index; ?>" data-bs-parent="#requestsAccordion">
                                    <div class="accordion-body bg-white p-4">
                                        <h6 class="fw-bold mb-2">Sender Information:</h6>
                                        <p class="small mb-3"><strong>Email:</strong> <a href="mailto:<?php echo htmlspecialchars($req['sender_email']); ?>"><?php echo htmlspecialchars($req['sender_email']); ?></a></p>

                                        <!-- Conversation Thread -->
                                        <h6 class="fw-bold mb-2"><i class="bi bi-chat-dots me-1 text-primary"></i> Conversation:</h6>
                                        <div class="mb-3" style="max-height:260px; overflow-y:auto;">
                                            <!-- Original message (sender bubble) -->
                                            <div class="d-flex mb-2">
                                                <div class="rounded-3 p-3 small" style="background:#f0f4ff; max-width:85%; border-left:3px solid #4f8ef7;">
                                                    <div class="fw-bold text-primary mb-1" style="font-size:0.8rem;"><?php echo htmlspecialchars($req['sender_name']); ?> <span class="text-muted fw-normal">(original)</span></div>
                                                    <div style="white-space:pre-wrap;"><?php echo htmlspecialchars($req['message']); ?></div>
                                                    <div class="text-muted mt-1" style="font-size:0.72rem;"><?php echo date('M d, Y H:i', strtotime($req['created_at'])); ?></div>
                                                </div>
                                            </div>
                                            <!-- Replies -->
                                            <?php if (!empty($replies_by_request[$req['id']])): ?>
                                                <?php foreach ($replies_by_request[$req['id']] as $reply): ?>
                                                    <?php $is_mine = ($reply['replier_id'] == $user['id']); ?>
                                                    <div class="d-flex mb-2 <?php echo $is_mine ? 'justify-content-end' : ''; ?>">
                                                        <div class="rounded-3 p-3 small" style="max-width:85%; <?php echo $is_mine ? 'background:#e8f5e9; border-right:3px solid #43a047;' : 'background:#fff3e0; border-left:3px solid #fb8c00;'; ?>">
                                                            <div class="fw-bold mb-1" style="font-size:0.8rem; color:<?php echo $is_mine ? '#2e7d32' : '#e65100'; ?>"><?php echo htmlspecialchars($reply['replier_name']); ?> <?php echo $is_mine ? '(you)' : ''; ?></div>
                                                            <div style="white-space:pre-wrap;"><?php echo htmlspecialchars($reply['message']); ?></div>
                                                            <div class="text-muted mt-1" style="font-size:0.72rem;"><?php echo date('M d, Y H:i', strtotime($reply['created_at'])); ?></div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Accept/Decline for Pending -->
                                        <?php if ($req['status'] === 'Pending'): ?>
                                            <div class="d-flex gap-2 mb-3">
                                                <form action="messages.php" method="POST" class="w-50">
                                                    <input type="hidden" name="action" value="update_request">
                                                    <input type="hidden" name="request_id" value="<?php echo $req['id']; ?>">
                                                    <input type="hidden" name="status" value="Accepted">
                                                    <button type="submit" class="btn btn-success btn-sm w-100 py-2"><i class="bi bi-check-lg me-1"></i> Accept</button>
                                                </form>
                                                <form action="messages.php" method="POST" class="w-50">
                                                    <input type="hidden" name="action" value="update_request">
                                                    <input type="hidden" name="request_id" value="<?php echo $req['id']; ?>">
                                                    <input type="hidden" name="status" value="Declined">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm w-100 py-2"><i class="bi bi-x-lg me-1"></i> Decline</button>
                                                </form>
                                            </div>
                                        <?php else: ?>
                                            <div class="text-center text-muted small mb-3">
                                                Inquiry marked as <strong><?php echo $req['status']; ?></strong> on <?php echo date("M d, Y", strtotime($req['created_at'])); ?>.
                                            </div>
                                            <?php if ($req['status'] === 'Accepted'): ?>
                                                <div class="d-grid mb-3">
                                                    <a href="chat.php?with=<?php echo $req['sender_user_id'] ? $req['sender_user_id'] : $req['skill_owner_id']; ?>" class="btn btn-primary btn-sm"><i class="bi bi-chat-dots-fill me-1"></i> Chat Now</a>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <!-- Reply Form -->
                                        <form action="messages.php" method="POST" class="mt-2">
                                            <input type="hidden" name="action" value="send_reply">
                                            <input type="hidden" name="request_id" value="<?php echo $req['id']; ?>">
                                            <input type="hidden" name="redirect_tab" value="received">
                                            <div class="input-group">
                                                <textarea name="reply_message" class="form-control form-control-sm" rows="2" placeholder="Type your reply..." required></textarea>
                                                <button type="submit" class="btn btn-primary btn-sm px-3"><i class="bi bi-send-fill"></i></button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- ── TAB 4: Sent Requests ── -->
            <div class="tab-pane fade p-4" id="sent" role="tabpanel" aria-labelledby="sent-tab">
                <h5 class="fw-bold mb-4 text-dark"><i class="bi bi-send text-primary me-2"></i>My Sent Requests</h5>
                
                <?php if (empty($sent_requests)): ?>
                    <div class="text-center py-5">
                        <div class="fs-1 text-muted"><i class="bi bi-send"></i></div>
                        <p class="text-muted mt-3">You haven't sent any swap requests yet. Visit 'Browse Skills' to find exchanges!</p>
                        <a href="browse-skills.php" class="btn btn-sm btn-premium mt-2">Browse Skills</a>
                    </div>
                <?php else: ?>
                    <div class="accordion" id="sentAccordion">
                        <?php foreach ($sent_requests as $si => $sreq): ?>
                            <div class="accordion-item mb-3 border rounded shadow-sm overflow-hidden">
                                <h2 class="accordion-header" id="sheading<?php echo $si; ?>">
                                    <button class="accordion-button collapsed bg-light text-dark py-3" type="button" data-bs-toggle="collapse" data-bs-target="#scollapse<?php echo $si; ?>">
                                        <div class="w-100 d-flex justify-content-between align-items-center pe-3">
                                            <div>
                                                <div class="fw-bold" style="font-size:0.95rem;">To: <?php echo htmlspecialchars($sreq['skill_owner_name']); ?></div>
                                                <small class="text-muted">For: <?php echo htmlspecialchars($sreq['skill_title']); ?></small>
                                            </div>
                                            <div>
                                                <?php if ($sreq['status'] === 'Pending'): ?>
                                                    <span class="badge bg-warning text-dark">Pending</span>
                                                <?php elseif ($sreq['status'] === 'Accepted'): ?>
                                                    <span class="badge bg-success me-2">Accepted</span>
                                                    <a href="chat.php?with=<?php echo $sreq['skill_owner_id']; ?>" class="btn btn-sm btn-primary py-1 px-2" onclick="event.stopPropagation();" style="font-size: 0.75rem;"><i class="bi bi-chat-dots-fill me-1"></i> Message</a>
                                                <?php else: ?>
                                                    <span class="badge bg-danger">Declined</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </button>
                                </h2>
                                <div id="scollapse<?php echo $si; ?>" class="accordion-collapse collapse" aria-labelledby="sheading<?php echo $si; ?>">
                                    <div class="accordion-body bg-white p-4">
                                        <!-- Conversation Thread -->
                                        <h6 class="fw-bold mb-2"><i class="bi bi-chat-dots me-1 text-primary"></i> Conversation:</h6>
                                        <div class="mb-3" style="max-height:260px; overflow-y:auto;">
                                            <!-- Original message -->
                                            <div class="d-flex justify-content-end mb-2">
                                                <div class="rounded-3 p-3 small" style="background:#e8f5e9; max-width:85%; border-right:3px solid #43a047;">
                                                    <div class="fw-bold mb-1" style="font-size:0.8rem; color:#2e7d32;">You (original)</div>
                                                    <div style="white-space:pre-wrap;"><?php echo htmlspecialchars($sreq['message']); ?></div>
                                                    <div class="text-muted mt-1" style="font-size:0.72rem;"><?php echo date('M d, Y H:i', strtotime($sreq['created_at'])); ?></div>
                                                </div>
                                            </div>
                                            <!-- Replies -->
                                            <?php if (!empty($replies_by_request[$sreq['id']])): ?>
                                                <?php foreach ($replies_by_request[$sreq['id']] as $reply): ?>
                                                    <?php $is_mine = ($reply['replier_id'] == $user['id']); ?>
                                                    <div class="d-flex mb-2 <?php echo $is_mine ? 'justify-content-end' : ''; ?>">
                                                        <div class="rounded-3 p-3 small" style="max-width:85%; <?php echo $is_mine ? 'background:#e8f5e9; border-right:3px solid #43a047;' : 'background:#f0f4ff; border-left:3px solid #4f8ef7;'; ?>">
                                                            <div class="fw-bold mb-1" style="font-size:0.8rem; color:<?php echo $is_mine ? '#2e7d32' : '#1565c0'; ?>"><?php echo htmlspecialchars($reply['replier_name']); ?> <?php echo $is_mine ? '(you)' : ''; ?></div>
                                                            <div style="white-space:pre-wrap;"><?php echo htmlspecialchars($reply['message']); ?></div>
                                                            <div class="text-muted mt-1" style="font-size:0.72rem;"><?php echo date('M d, Y H:i', strtotime($reply['created_at'])); ?></div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($sreq['status'] === 'Accepted'): ?>
                                            <div class="d-grid mb-3">
                                                <a href="chat.php?with=<?php echo $sreq['skill_owner_id']; ?>" class="btn btn-primary btn-sm"><i class="bi bi-chat-dots-fill me-1"></i> Chat Now</a>
                                            </div>
                                        <?php endif; ?>
                                        <!-- Reply Form for sender -->
                                        <form action="messages.php" method="POST" class="mt-2">
                                            <input type="hidden" name="action" value="send_reply">
                                            <input type="hidden" name="request_id" value="<?php echo $sreq['id']; ?>">
                                            <input type="hidden" name="redirect_tab" value="sent">
                                            <div class="input-group">
                                                <textarea name="reply_message" class="form-control form-control-sm" rows="2" placeholder="Continue the conversation..." required></textarea>
                                                <button type="submit" class="btn btn-primary btn-sm px-3"><i class="bi bi-send-fill"></i></button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div>
    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    // Read the query parameter 'tab' from the URL
    const urlParams = new URLSearchParams(window.location.search);
    const activeTab = urlParams.get('tab');
    if (activeTab) {
        // Find the tab button matching the target param
        const tabEl = document.querySelector(`#messagesDashboardTab button[id="${activeTab}-tab"]`);
        if (tabEl) {
            const tab = new bootstrap.Tab(tabEl);
            tab.show();
        }
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
