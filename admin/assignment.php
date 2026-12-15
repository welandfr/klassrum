<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
require_teacher();
if (!schema_installed()) {
    redirect('admin/settings.php');
}
$me = sso_user();

/**
 * The orgs this teacher may create assignments in: installed orgs their linked GitHub account owns.
 * @return array{0:string[],1:string[]} [orgs, orgs that could not be checked]
 */
function teacher_orgs(): array
{
    static $result;
    $user = linked_user(sso_user());
    return $result ??= $user ? gh_owned_orgs($user['github_login']) : [[], []];
}

// Teachers only see their own assignments; anyone else's id is "not found".
$id = (int) ($_GET['id'] ?? 0);
$a = $id ? q('SELECT * FROM assignments WHERE id = ? AND owner = ?', [$id, $me])->fetch() : null;
if ($id && !$a) {
    http_response_code(404);
    exit('No such assignment.');
}
// The org can't change once repos exist in it.
$orgLocked = $a && q('SELECT 1 FROM teams WHERE assignment_id = ? LIMIT 1', [$a['id']])->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $f = [
            'org' => $orgLocked ? $a['org'] : trim((string) ($_POST['org'] ?? '')),
            'title' => trim((string) $_POST['title']),
            'slug' => strtolower(trim((string) $_POST['slug'])),
            'template' => trim((string) $_POST['template']),
            'max_team_size' => max(1, min(50, (int) $_POST['max_team_size'])),
            'is_open' => isset($_POST['is_open']) ? 1 : 0,
        ];
        try {
            if ($f['title'] === '') {
                throw new UserError('Title is required.');
            }
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $f['slug'])) {
                throw new UserError('Slug must be lowercase letters, digits and dashes (max 40).');
            }
            // Checked when the org is chosen; an assignment keeps its org even if ownership changes later.
            if (!$orgLocked && (!$a || $f['org'] !== $a['org']) && !in_array($f['org'], teacher_orgs()[0], true)) {
                throw new UserError('Choose an organization you own where the GitHub App is installed.');
            }
            // Accept "owner/repo" or a github.com URL.
            if (!preg_match('~^(?:https://github\.com/)?([\w.-]+)/([\w.-]+?)(?:\.git)?/?$~', $f['template'], $m)) {
                throw new UserError('Template must be "owner/repo" or a GitHub URL.');
            }
            [$s, $tpl] = gh($f['org'], 'GET', '/repos/' . rawurlencode($m[1]) . '/' . rawurlencode($m[2]));
            if ($s !== 200) {
                throw new UserError("Template repo {$m[1]}/{$m[2]} is not accessible to the GitHub App (HTTP $s). "
                    . "It must be public, or private in {$f['org']}.");
            }
            if (empty($tpl['is_template'])) {
                throw new UserError("{$m[1]}/{$m[2]} is not marked as a template repository (repo Settings → Template repository).");
            }
            $params = [$f['org'], $f['title'], $f['slug'], $tpl['owner']['login'], $tpl['name'], $f['max_team_size'], $f['is_open']];
            try {
                if ($a) {
                    q('UPDATE assignments SET org = ?, title = ?, slug = ?, template_owner = ?, template_repo = ?, max_team_size = ?, is_open = ?
                       WHERE id = ?', [...$params, $a['id']]);
                } else {
                    q('INSERT INTO assignments (org, title, slug, template_owner, template_repo, max_team_size, is_open, invite_code, owner)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [...$params, bin2hex(random_bytes(8)), $me]);
                    $id = (int) db()->lastInsertId();
                }
            } catch (PDOException $e) {
                throw is_duplicate_key($e) ? new UserError("Another assignment in {$f['org']} already uses that slug.") : $e;
            }
            flash('ok', 'Saved.');
            if (!$a || $a['org'] !== $f['org']) {
                check_org_base_permission($f['org']);
            }
            redirect('admin/assignment.php?id=' . $id);
        } catch (UserError $e) {
            flash('err', $e->getMessage());
            $_SESSION['form'] = $f;  // repopulate the form after the redirect
            redirect('admin/assignment.php' . ($id ? "?id=$id" : ''));
        }
    } elseif ($action === 'delete_assignment' && $a) {
        // Only without teams: their repos and members would otherwise lose their assignment.
        $n = q('DELETE FROM assignments WHERE id = ? AND NOT EXISTS (SELECT 1 FROM teams WHERE assignment_id = ?)',
            [$a['id'], $a['id']])->rowCount();
        if ($n) {
            flash('ok', "Deleted the assignment “{$a['title']}”.");
            redirect('admin/');
        }
        flash('err', 'The assignment has teams, so it can\'t be deleted. Close it instead.');
        redirect('admin/assignment.php?id=' . $a['id']);
    } elseif ($action === 'retry' && $a) {
        [$ok, $failed] = retry_failed_invites((int) $a['id']);
        flash($failed ? 'err' : 'ok', "Retried invitations: $ok succeeded, $failed failed.");
        redirect('admin/assignment.php?id=' . $a['id']);
    } elseif ($action === 'remove_member' && $a) {
        $teamId = (int) $_POST['team_id'];
        $sso = (string) $_POST['sso_user'];
        $team = q('SELECT * FROM teams WHERE id = ? AND assignment_id = ?', [$teamId, $a['id']])->fetch();
        if (!$team) {
            redirect('admin/assignment.php?id=' . $a['id']);
        }
        $members = array_column(team_members($teamId), 'sso_user');
        if (!empty($_POST['delete_repo']) && $members === [$sso] && $team['repo_url'] !== null) {
            $error = delete_repo($team);
            if ($error === null) {
                delete_team($teamId);
                flash('ok', "Removed $sso, deleted the repo {$team['repo_name']} on GitHub and the team.");
                redirect('admin/assignment.php?id=' . $a['id']);
            }
            flash('err', "Could not delete the repo, so only the member was removed. $error");
        }
        $error = remove_member($teamId, $sso);
        flash('ok', "Removed $sso from the team.");
        if ($error !== null) {
            flash('err', "Removing them on GitHub failed; check the repo's collaborators by hand. $error");
        }
        redirect('admin/assignment.php?id=' . $a['id']);
    } elseif ($action === 'create_repo' && $a) {
        $teamId = (int) $_POST['team_id'];
        try {
            if (!q('SELECT 1 FROM teams WHERE id = ? AND assignment_id = ?', [$teamId, $a['id']])->fetch()) {
                throw new UserError('That team does not exist.');
            }
            create_repo($teamId);
            flash('ok', 'Repository created and members invited.');
        } catch (UserError $e) {
            flash('err', $e->getMessage());
        }
        redirect('admin/assignment.php?id=' . $a['id']);
    } elseif ($action === 'unreserve' && $a) {
        q('DELETE FROM team_reservations WHERE assignment_id = ? AND team_id = ? AND sso_user = ?',
            [$a['id'], (int) $_POST['team_id'], (string) $_POST['sso_user']]);
        flash('ok', 'Reservation for ' . $_POST['sso_user'] . ' removed.');
        redirect('admin/assignment.php?id=' . $a['id']);
    } elseif ($action === 'delete_team' && $a) {
        q('DELETE FROM teams WHERE id = ? AND assignment_id = ?', [(int) $_POST['team_id'], $a['id']]);
        flash('ok', 'Team removed from the app. Its repo is still on GitHub.');
        redirect('admin/assignment.php?id=' . $a['id']);
    } elseif ($action === 'sync' && $a) {
        // Recomputed rather than taken from the form, so only what is still true gets applied.
        try {
            $diffs = github_differences($a);
            apply_github_differences($diffs);
            flash('ok', 'Updated from GitHub: ' . count($diffs) . ' change(s).');
        } catch (RuntimeException $e) {
            flash('err', 'Could not read GitHub, nothing changed: ' . $e->getMessage());
        }
        redirect('admin/assignment.php?id=' . $a['id']);
    }
}

// A shell script that clones the assignment's repos (?clone=1), for the teacher to run on their own computer.
if ($a && isset($_GET['clone'])) {
    $quote = fn(string $v) => "'" . str_replace("'", "'\\''", $v) . "'";
    $repos = q('SELECT repo_name FROM teams WHERE assignment_id = ? AND repo_url IS NOT NULL ORDER BY repo_name', [$a['id']])->fetchAll(PDO::FETCH_COLUMN);
    header('Content-Type: text/x-shellscript; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $a['slug'] . '-clone.sh"');
    echo "#!/bin/sh\n"
        . '# Clones the repositories of "' . preg_replace('/[\x00-\x1f]+/', ' ', $a['title']) . '" (' . $a['org'] . ') into the folder '
        . $a['slug'] . "/,\n# or updates those already cloned there, so it can be run again later: sh {$a['slug']}-clone.sh\n"
        . "# Needs git and an SSH key on a GitHub account with access to the repositories.\n"
        . '# Generated by ' . APP_NAME . ' on ' . gmdate('Y-m-d H:i') . " UTC.\n\n"
        . 'mkdir -p ' . $quote($a['slug']) . ' && cd ' . $quote($a['slug']) . " || exit 1\n"
        . 'org=' . $quote($a['org']) . "\nfailed=0\n\n"
        . "get() {\n"
        . "    if [ -d \"$1/.git\" ]; then\n"
        . "        echo \"Updating $1\"\n"
        . "        git -C \"$1\" pull -q --ff-only\n"
        . "    else\n"
        . "        echo \"Cloning $1\"\n"
        . "        git clone -q \"git@github.com:\$org/$1.git\"\n"
        . "    fi || { echo \"FAILED: $1\" >&2; failed=$((failed + 1)); }\n"
        . "}\n\n";
    foreach ($repos as $r) {
        echo 'get ' . $quote($r) . "\n";
    }
    echo "\necho \"Done: " . count($repos) . " repositories, \$failed failed.\"\n[ \"\$failed\" -eq 0 ]\n";
    exit;
}

// Commit statistics are read from GitHub on request (?stats=1, or ?stats=csv and ?stats=csv-teams for downloads).
$stats = $statsError = null;
if ($a && isset($_GET['stats'])) {
    try {
        $stats = commit_stats($a);
    } catch (RuntimeException $e) {
        $statsError = $e->getMessage();
    }
    if (in_array($_GET['stats'], ['csv', 'csv-teams'], true) && $stats !== null) {
        $perTeam = $_GET['stats'] === 'csv-teams';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $a['slug'] . ($perTeam ? '-teams.csv"' : '-students.csv"'));
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");  // BOM, so Excel reads it as UTF-8
        // Team names, author names and commit messages are the students' text: keep spreadsheets from running it as a formula.
        $put = fn(array $row) => fputcsv($out, array_map(
            fn($v) => is_string($v) && $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'" . $v : $v, $row), ',', '"', '');
        $put($perTeam
            ? ['team', 'repository', 'repository_url', 'members', 'usernames', 'commits', 'commits_per_member', 'lines_added', 'lines_removed',
                'last_commit', 'last_message', 'other_commits', 'other_authors', 'error']
            : ['username', 'name', 'github', 'team', 'repository', 'repository_url', 'commits', 'lines_added', 'lines_removed', 'last_commit',
                'team_commits', 'team_other_commits', 'team_last_commit', 'team_last_message', 'error']);
        foreach (q('SELECT * FROM teams WHERE assignment_id = ? ORDER BY name', [$a['id']])->fetchAll() as $t) {
            $st = $stats[$t['id']] ?? null;
            $error = $st['error'] ?? null;
            if ($error !== null) {
                $st = null;  // unknown, not zero
            }
            $tm = team_members((int) $t['id']);
            if ($perTeam) {
                $all = $st ? [...array_values($st['members']), $st['other']] : [];
                $put([$t['name'], $t['repo_name'], $t['repo_url'] ?? '',
                    implode(', ', array_map(fn($m) => person_name($m['sso_user']) ?: $m['sso_user'], $tm)),
                    implode(', ', array_column($tm, 'sso_user')),
                    $st['commits'] ?? '',
                    $st ? implode(', ', array_map(fn($m) => $m['sso_user'] . ': ' . ($st['members'][$m['sso_user']]['commits'] ?? 0), $tm)) : '',
                    $st ? array_sum(array_column($all, 'additions')) : '', $st ? array_sum(array_column($all, 'deletions')) : '',
                    $st['last']['date'] ?? '', $st['last']['message'] ?? '',
                    $st['other']['commits'] ?? '', $st ? implode(', ', array_keys($st['other']['authors'])) : '', $error ?? '']);
                continue;
            }
            foreach ($tm as $m) {
                $ms = $st['members'][$m['sso_user']] ?? null;
                $put([$m['sso_user'], person_name($m['sso_user']), $m['github_login'], $t['name'], $t['repo_name'], $t['repo_url'] ?? '',
                    $ms['commits'] ?? '', $ms['additions'] ?? '', $ms['deletions'] ?? '', $ms['last'] ?? '',
                    $st['commits'] ?? '', $st['other']['commits'] ?? '', $st['last']['date'] ?? '', $st['last']['message'] ?? '', $error ?? '']);
            }
        }
        exit;
    }
}

/** "12 commits · +340 −20 · last 2026-12-10" for a member's (or the other authors') statistics. */
function stats_line(array $s): string
{
    return $s['commits'] === 0 ? 'no commits'
        : $s['commits'] . ($s['commits'] === 1 ? ' commit' : ' commits') . " · +{$s['additions']} −{$s['deletions']} · last " . stats_date($s['last']);
}

/** The day of a commit, with the exact time as a tooltip. HTML. */
function stats_date(string $iso): string
{
    return '<span title="' . h($iso) . '">' . date('Y-m-d', strtotime($iso)) . '</span>';
}

// A new assignment can start as a copy of an old one (?copy=id): its settings, not its teams.
$copy = !$a && isset($_GET['copy'])
    ? q('SELECT * FROM assignments WHERE id = ? AND owner = ?', [(int) $_GET['copy'], $me])->fetch() : null;
$src = $a ?: $copy;
$f = $_SESSION['form'] ?? ($src ? [
    'org' => $src['org'],
    'title' => $src['title'],
    'slug' => $src['slug'],
    'template' => "{$src['template_owner']}/{$src['template_repo']}",
    'max_team_size' => $src['max_team_size'],
    'is_open' => $a ? $a['is_open'] : 1,
] : ['org' => '', 'title' => '', 'slug' => '', 'template' => '', 'max_team_size' => 1, 'is_open' => 1]);
unset($_SESSION['form']);

if ($orgLocked) {
    $orgField = '<p><code>' . h($f['org']) . '</code> <span class="muted">(fixed: teams already exist)</span></p>';
} else {
    $github = linked_user($me);
    try {
        [$orgs, $unchecked] = teacher_orgs();
    } catch (RuntimeException $e) {
        [$orgs, $unchecked] = [[], []];
        flash('err', $e->getMessage());
    }
    if ($f['org'] !== '' && !in_array($f['org'], $orgs, true)) {
        $orgs[] = $f['org'];  // keep the saved value visible even if the app was uninstalled
    }
    $orgField = '<select name="org" required><option value="">Choose…</option>';
    foreach ($orgs as $o) {
        $orgField .= '<option' . ($o === $f['org'] ? ' selected' : '') . '>' . h($o) . '</option>';
    }
    $appUrl = gh_app_url();
    $install = $appUrl
        ? '<a href="' . h($appUrl . '/installations/new') . '">' . h($appUrl . '/installations/new') . '</a>'
        : 'the app\'s page on GitHub (<i>Settings → Developer settings → GitHub Apps → Edit → Install App</i>)';
    $orgField .= '</select>'
        . ($github ? '<p class="muted">Orgs where the GitHub App is installed and your GitHub account <b>' . h($github['github_login'])
            . '</b> is an owner.</p>'
            : '<p class="err">Connect your GitHub account to see the orgs you own: <a href="'
            . h(url('oauth.php?return=' . urlencode('admin/assignment.php'))) . '">Connect GitHub account</a> '
            . '(unsaved input in this form is lost).</p>')
        . ($unchecked ? '<p class="err">Could not check your membership in ' . h(implode(', ', $unchecked)) . '. The GitHub App needs the '
            . 'permission <i>Organization → Members: Read-only</i>, accepted by each org (see the README).</p>' : '')
        // Expanded while no org is available yet.
        . '<details' . ($orgs ? '' : ' open') . '><summary>Adding a new group\'s org</summary>'
        . '<p>Step by step in the <a href="' . h(url('admin/guide.php#org')) . '">teacher guide</a>. In short:</p><ol>'
        . '<li>Open ' . $install . '.</li>'
        . '<li>Choose the group\'s org. You must be an owner of it; otherwise GitHub only sends an install request to the owners. '
        . 'If only the org that owns the app is offered, the app is private: in the app\'s settings, '
        . '<i>Advanced → Make public</i>.</li>'
        . '<li>Select <i>All repositories</i> and click <i>Install</i>.</li>'
        . '<li>Adjust the org\'s <i>Settings → Member privileges</i> as in the <a href="' . h(url('admin/guide.php#settings')) . '">teacher guide</a>.</li>'
        . '<li>Reload this page (unsaved input in this form is lost); the org then appears in the list.</li>'
        . '</ol></details>';
}

page_start($a ? $a['title'] : 'New assignment');
echo pending_migrations_notice();
echo '<p><a href="' . h(url('admin/')) . '">← My assignments</a></p>';
if ($a) {
    echo '<p>Join link for students: <code>' . h(url('join.php?code=' . $a['invite_code'])) . '</code></p>'
        . '<p><a href="' . h(url('admin/assignment.php?copy=' . $a['id'])) . '">Copy to a new assignment</a> '
        . '<span class="muted">(same settings, e.g. for another group\'s org; teams are not copied)</span></p>';
} elseif ($copy) {
    echo '<p class="muted">Copied from <b>' . h($copy['title']) . '</b> (' . h($copy['org']) . '). Check the settings, '
        . 'especially the organization, and save to create the new assignment with its own join link.</p>';
}

echo '<fieldset><legend>' . ($a ? 'Edit' : 'Create') . '</legend><form method="post">' . csrf_field()
    . '<input type="hidden" name="action" value="save">'
    . '<label>GitHub organization</label>' . $orgField
    . '<label>Title</label><input type="text" name="title" value="' . h($f['title']) . '" required>'
    . '<label>Slug (repo name prefix)</label><input type="text" name="slug" value="' . h($f['slug']) . '" required pattern="[a-z0-9][a-z0-9-]{0,39}">'
    . '<p class="muted">Repos are named <code>&lt;slug&gt;-&lt;member1&gt;-&lt;member2&gt;…</code> after the members\' Arcada usernames, '
    . 'in join order. Changing the slug only affects repos created after that.</p>'
    . '<label>Template repository</label><input type="text" name="template" value="' . h($f['template']) . '" placeholder="owner/assignment1-template" required>'
    . '<p class="muted">Any template repository the app can read: public, or private in the chosen org.</p>'
    . '<label>Max team size</label><input type="number" name="max_team_size" min="1" max="50" value="' . (int) $f['max_team_size'] . '">'
    . '<p class="muted">1 = individual assignment: the repo is created right away. For teams, the repo is created when the team is full, '
    . 'or earlier when a member says the team is ready.</p>'
    . '<label><input type="checkbox" name="is_open"' . ($f['is_open'] ? ' checked' : '') . '> Open for new teams and joins</label>'
    . '<p><button>Save</button></p></form></fieldset>';

if ($a && !$orgLocked) {
    echo '<div class="actions">' . confirm_button('delete_assignment', [], 'Delete assignment',
        "Delete the assignment “{$a['title']}”? Its join link stops working. It has no teams, so nothing on GitHub is affected.",
        '', 'danger') . '</div>';
} elseif ($a) {
    echo '<p class="muted">An assignment with teams can\'t be deleted; untick “Open for new teams and joins” to close it instead.</p>';
}

if ($a) {
    $teams = q('SELECT * FROM teams WHERE assignment_id = ? ORDER BY name', [$a['id']])->fetchAll();
    echo '<h2>Teams (' . count($teams) . ')</h2>';
    if ($teams) {
        // Read-only check on every page view; changes are only applied with the button.
        try {
            $diffs = github_differences($a);
            if ($diffs) {
                echo '<fieldset><legend>Changed on GitHub</legend><ul>';
                foreach ($diffs as $d) {
                    echo '<li>' . h($d['text']) . '</li>';
                }
                echo '</ul><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="sync">'
                    . '<button>Update the app to match</button></form></fieldset>';
            } else {
                echo '<p class="muted">In sync with GitHub.</p>';
            }
        } catch (RuntimeException $e) {
            echo '<p class="err">Could not compare with GitHub: ' . h($e->getMessage()) . '</p>';
        }

        echo '<form class="actions"><input type="hidden" name="id" value="' . $a['id'] . '">'
            . '<button name="stats" value="1" class="secondary">' . ($stats === null ? 'Show commit statistics' : 'Refresh commit statistics') . '</button>'
            . ($stats !== null ? '<a href="' . h(url('admin/assignment.php?id=' . $a['id'] . '&stats=csv')) . '">CSV per student</a>'
                . '<a href="' . h(url('admin/assignment.php?id=' . $a['id'] . '&stats=csv-teams')) . '">CSV per team</a>' : '')
            . '<a href="' . h(url('admin/assignment.php?id=' . $a['id'] . '&clone=1')) . '" title="A shell script that clones every repository, or updates those already cloned">Download clone script</a></form>';
        if ($statsError !== null) {
            echo '<p class="err">Could not read the commits from GitHub: ' . h($statsError) . '</p>';
        } elseif ($stats !== null) {
            $read = array_filter($stats, fn($st) => $st['error'] === null);
            $active = count(array_filter($read, fn($st) => $st['commits'] > 0));
            $memberStats = array_merge(...array_values(array_map(fn($st) => array_values($st['members']), $read)));
            $other = array_sum(array_map(fn($st) => $st['other']['commits'], $read));
            $failed = count($stats) - count($read);
            echo '<fieldset><legend>Commit statistics</legend><ul>'
                . "<li><b>$active</b> of " . count($read) . ' repositories have commits after the initial one.</li>'
                . '<li><b>' . count(array_filter($memberStats, fn($m) => $m['commits'] > 0)) . '</b> of ' . count($memberStats)
                . ' students in those teams have commits of their own.</li>'
                . '<li>' . array_sum(array_column($read, 'commits')) . ' commits in total'
                . ($other ? ", of which $other by other authors: not matched to a member's GitHub account, e.g. made with an "
                    . 'email address that isn\'t added to it' : '') . '.</li>'
                . ($failed ? "<li class=\"err\">Repositories that could not be read: $failed</li>" : '')
                . '</ul><p class="muted">Counted on each repository\'s default branch, without merge commits and the initial commit '
                . 'from the template. Lines are added (+) and removed (−).</p></fieldset>';
        }

        echo '<table><tr><th>Team</th><th>Repository</th><th>Members</th><th></th></tr>';
        foreach ($teams as $t) {
            $tm = team_members((int) $t['id']);
            $st = $stats[$t['id']] ?? null;
            // Only offered for the last member, so a repo is never deleted under other students.
            $deleteRepo = count($tm) === 1 && $t['repo_url'] !== null
                ? '<label><input type="checkbox" name="delete_repo" value="1"> Delete the repo ' . h($t['repo_name'])
                    . ' on GitHub as well, and the team</label><p class="muted">This can\'t be undone.</p>'
                : '';
            $members = array_map(fn($m) => h(person($m['sso_user'], $m['github_login'] ?? '?'))
                . ($m['invite_status'] === 'failed' ? ' <span class="err" title="' . h($m['invite_error']) . '">invite failed</span>' : '')
                . ' ' . confirm_button('remove_member', ['team_id' => $t['id'], 'sso_user' => $m['sso_user']], 'remove',
                    "Remove {$m['sso_user']} from “{$t['name']}”? Their access to the repo on GitHub is removed too.", $deleteRepo)
                . (isset($st['members'][$m['sso_user']]) && $st['error'] === null
                    ? '<br><small class="muted">' . stats_line($st['members'][$m['sso_user']]) . '</small>' : ''),
                $tm);
            if ($st && $st['other']['commits']) {
                $members[] = '<span class="muted">Other authors: ' . h(implode(', ', array_keys($st['other']['authors']))) . '</span>'
                    . '<br><small class="muted">' . stats_line($st['other']) . '</small>';
            }
            foreach (team_reservations((int) $t['id']) as $r) {
                $members[] = '<span class="muted">' . h(person($r)) . ' (reserved, not joined)</span> <form method="post" style="display:inline">'
                    . csrf_field() . '<input type="hidden" name="action" value="unreserve"><input type="hidden" name="team_id" value="' . $t['id'] . '">'
                    . '<input type="hidden" name="sso_user" value="' . h($r) . '"><button class="small secondary">unreserve</button></form>';
            }
            echo '<tr><td>' . h($t['name']) . ($t['looking'] && $t['repo_url'] === null ? ' <span class="badge">Looking</span>' : '') . '</td><td>'
                . ($t['repo_url'] !== null ? '<a href="' . h($t['repo_url']) . '">' . h($t['repo_name']) . '</a>'
                    : ($t['creating_since'] !== null ? '<span class="muted">being created</span>'
                        : '<span class="muted">waiting for members</span> <form method="post" style="display:inline">' . csrf_field()
                            . '<input type="hidden" name="action" value="create_repo"><input type="hidden" name="team_id" value="' . $t['id'] . '">'
                            . '<button class="small">Create repo</button></form>'))
                . ($st === null ? '' : '<br><small class="' . ($st['error'] !== null ? 'err">Could not be read: ' . h($st['error'])
                    : 'muted">' . ($st['commits'] === 0 ? 'no commits' : $st['commits'] . ($st['truncated'] ? '+' : '')
                        . ($st['commits'] === 1 ? ' commit' : ' commits') . ' · last ' . stats_date($st['last']['date'])
                        . ': ' . h($st['last']['message']))) . '</small>') . '</td>'
                . '<td>' . implode('<br>', $members) . '</td><td>'
                . confirm_button('delete_team', ['team_id' => $t['id']], 'Delete team',
                    "Delete the team “{$t['name']}” from the app? Its members can then create or join another team. The repo stays on GitHub.")
                . '</td></tr>';
        }
        $failed = (int) q("SELECT COUNT(*) FROM team_members WHERE assignment_id = ? AND invite_status = 'failed'", [$a['id']])->fetchColumn();
        echo '</table>' . ($failed ? '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="retry">'
            . "<button>Retry failed invitations ($failed)</button></form>" : '');
    }
}
page_end();
