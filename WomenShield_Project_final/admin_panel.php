<?php

// Get the currently logged-in administrator ID.
$currentAdminId = (int)($_SESSION['uid'] ?? 0);

// Only verified administrators can access this page.
if (empty($admin) || !$admin) {
    http_response_code(403);
    exit('Forbidden');
}

// Dashboard statistics
$stats = [
    'users' => (int)q('SELECT COUNT(*) FROM users WHERE role="user"')->fetchColumn(),

    'active_users' => (int)q('SELECT COUNT(*) FROM users WHERE role="user" AND active=1')->fetchColumn(),

    'reports' => (int)q('SELECT COUNT(*) FROM incidents')->fetchColumn(),

    'pending' => (int)q('SELECT COUNT(*) FROM incidents WHERE status="pending"')->fetchColumn(),

    'verified' => (int)q('SELECT COUNT(*) FROM incidents WHERE status="verified"')->fetchColumn(),

    'journeys' => (int)q('SELECT COUNT(*) FROM journeys')->fetchColumn()
];

// Get all users
$users = q(
    'SELECT id,name,email,role,active FROM users ORDER BY id DESC'
)->fetchAll(PDO::FETCH_ASSOC);

// Get incident reports
$reports = q(
    'SELECT i.id,i.user_id,i.description,i.category,i.severity,
            i.occurred,i.area,i.status,i.score,i.reason,i.mime,
            u.name AS reporter,u.email
     FROM incidents i
     LEFT JOIN users u ON u.id=i.user_id
     ORDER BY i.id DESC LIMIT 100'
)->fetchAll(PDO::FETCH_ASSOC);

// Recent activity
$logs = q(
    'SELECT l.id,l.event,l.created,u.email
     FROM logs l
     LEFT JOIN users u ON u.id=l.user_id
     ORDER BY l.id DESC LIMIT 30'
)->fetchAll(PDO::FETCH_ASSOC);

// Data retention settings
$retention = (int)q(
    'SELECT value FROM settings WHERE name="retention_days"'
)->fetchColumn();

?>

<section class="hero admin-hero">

    <small>SECURE ADMINISTRATION</small>

    <h1>Admin Dashboard</h1>

    <p>
        Manage accounts, review incident reports
        and monitor system activity.
    </p>

</section>


<!-- Dashboard Statistics -->

<div class="stats">

    <div class="stat">
        <b><?=e($stats['users'])?></b>
        <span>Registered users</span>
    </div>

    <div class="stat">
        <b><?=e($stats['active_users'])?></b>
        <span>Active users</span>
    </div>

    <div class="stat">
        <b><?=e($stats['reports'])?></b>
        <span>Total reports</span>
    </div>

    <div class="stat">
        <b><?=e($stats['pending'])?></b>
        <span>Pending reports</span>
    </div>

    <div class="stat">
        <b><?=e($stats['verified'])?></b>
        <span>Verified reports</span>
    </div>

    <div class="stat">
        <b><?=e($stats['journeys'])?></b>
        <span>Journeys created</span>
    </div>

</div>


<!-- User Management -->

<section>

    <h2>User and role management</h2>

    <p>
        Only administrators can change roles or deactivate
        user accounts. Your own administrator role cannot
        be changed here.
    </p>

    <div class="table-wrap">

        <table>

            <thead>
                <tr>
                    <th>ID</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>

            <tbody>

            <?php foreach ($users as $person): ?>

                <tr>

                    <td><?=e($person['id'])?></td>

                    <td><?=e($person['name'])?></td>

                    <td><?=e($person['email'])?></td>

                    <td>
                        <span class="badge <?=$person['role']==='admin'?'b-admin':'b-user'?>">
                            <?=e($person['role'])?>
                        </span>
                    </td>

                    <td>
                        <span class="badge <?=$person['active']?'b-ok':'b-off'?>">
                            <?=$person['active']?'Active':'Disabled'?>
                        </span>
                    </td>

                    <td>

                    <?php if ((int)$person['id'] !== $currentAdminId && $person['role'] === 'user'): ?>

                        <?php form('setrole'); ?>

                        <input type="hidden" name="uid" value="<?=e($person['id'])?>">

                        <input type="hidden" name="role" value="admin">

                        <button type="submit">Make admin</button>
                        </form>


                        <?php form('userstatus'); ?>

                        <input type="hidden" name="uid" value="<?=e($person['id'])?>">

                        <input type="hidden" name="active" value="<?=$person['active']?0:1?>">

                        <button type="submit">
                            <?=$person['active']?'Deactivate':'Activate'?>
                        </button>
                        </form>


                    <?php elseif ((int)$person['id'] !== $currentAdminId && $person['role'] === 'admin'): ?>

                        <?php form('setrole'); ?>

                        <input type="hidden" name="uid" value="<?=e($person['id'])?>">

                        <input type="hidden" name="role" value="user">

                        <button type="submit">Make user</button>
                        </form>


                    <?php else: ?>

                        <span class="muted">Current account</span>

                    <?php endif; ?>

                    </td>

                </tr>

            <?php endforeach; ?>

            </tbody>

        </table>

    </div>

</section>


<!-- Incident Report Moderation -->

<section>

    <h2>Incident report moderation</h2>

    <p>
        Review submitted reports before marking them verified.
        Pending reports are not confirmed incidents.
    </p>

    <div class="table-wrap">

        <table>

            <thead>
                <tr>
                    <th>Report</th>
                    <th>Reporter</th>
                    <th>Details</th>
                    <th>Score</th>
                    <th>Status</th>
                    <th>Evidence</th>
                    <th>Moderation</th>
                </tr>
            </thead>

            <tbody>

            <?php foreach ($reports as $report): ?>

                <tr>

                    <td>
                        #<?=e($report['id'])?>
                        <br>
                        <small><?=e($report['occurred'])?></small>
                    </td>

                    <td>
                        <?=e($report['reporter'] ?? 'Unknown')?>
                        <br>
                        <small><?=e($report['email'] ?? '')?></small>
                    </td>

                    <td>
                        <strong><?=e($report['category'])?></strong>
                        · Severity <?=e($report['severity'])?>

                        <br>

                        <?=e($report['area'])?>

                        <p><?=e($report['description'])?></p>

                        <small><?=e($report['reason'])?></small>
                    </td>

                    <td><?=e($report['score'] ?? 'N/A')?></td>

                    <td>

                        <span class="badge <?=$report['status']==='verified'?'b-verified':($report['status']==='rejected'?'b-rejected':'b-pending')?>">

                            <?=e($report['status'])?>

                        </span>

                    </td>

                    <td>

                        <?php if ($report['mime']): ?>

                            <a href="index.php?image=<?=e($report['id'])?>"
                               target="_blank"
                               rel="noopener">
                                View image
                            </a>

                        <?php else: ?>

                            —

                        <?php endif; ?>

                    </td>

                    <td>

                        <?php form('moderate'); ?>

                        <input type="hidden"
                               name="rid"
                               value="<?=e($report['id'])?>">

                        <select name="status" aria-label="Report status">

                            <option value="pending"
                                <?=$report['status']==='pending'?'selected':''?>>
                                Pending
                            </option>

                            <option value="verified"
                                <?=$report['status']==='verified'?'selected':''?>>
                                Verified
                            </option>

                            <option value="rejected"
                                <?=$report['status']==='rejected'?'selected':''?>>
                                Rejected
                            </option>

                        </select>

                        <button type="submit">Save</button>

                        </form>

                    </td>

                </tr>

            <?php endforeach; ?>

            <?php if (!$reports): ?>

                <tr>
                    <td colspan="7">No incident reports yet.</td>
                </tr>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>


<!-- System Settings -->

<section>

    <h2>System settings</h2>

    <p>
        Incident reports and audit logs are automatically deleted after the configured retention period to maintain data privacy and storage efficiency.
    </p>

    <?php form('settings'); ?>

    <label>
        Data retention period (days)

        <input
            type="number"
            name="days"
            min="30"
            max="3650"
            value="<?=e($retention)?>"
            required
        >

    </label>

    <button type="submit">Update retention period</button>

    </form>

</section>


<!-- Recent Activity -->

<section>

    <h2>Recent activity</h2>

    <div class="table-wrap">

        <table>

            <thead>
                <tr>
                    <th>Time</th>
                    <th>Account</th>
                    <th>Event</th>
                </tr>
            </thead>

            <tbody>

            <?php foreach ($logs as $entry): ?>

                <tr>

                    <td><?=e($entry['created'])?></td>

                    <td><?=e($entry['email'] ?? 'System')?></td>

                    <td><?=e($entry['event'])?></td>

                </tr>

            <?php endforeach; ?>

            <?php if (!$logs): ?>

                <tr>
                    <td colspan="3">No activity recorded yet.</td>
                </tr>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>
