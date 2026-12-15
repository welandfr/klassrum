<?php
declare(strict_types=1);

/** An error whose message is safe and meant to be shown to the user. */
class UserError extends RuntimeException
{
}

/** A repo creation that hasn't finished after this long was abandoned (e.g. the request was killed). */
const STALE_TEAM_MINUTES = 10;

function linked_user(string $sso): ?array
{
    return q('SELECT * FROM users WHERE sso_user = ?', [$sso])->fetch() ?: null;
}

function my_team(int $assignmentId, string $sso): ?array
{
    return q('SELECT t.* FROM teams t JOIN team_members m ON m.team_id = t.id
              WHERE m.assignment_id = ? AND m.sso_user = ?', [$assignmentId, $sso])->fetch() ?: null;
}

/**
 * Saves the user's real name from the SSO login, once per session or when it changes, so other
 * users' lists can show it. Errors are ignored: e.g. before the migration that adds the table.
 */
function remember_name(string $sso): void
{
    $name = sso_attr('displayName');
    if ($name === '' || ($_SESSION['saved_name'] ?? null) === $name) {
        return;
    }
    try {
        q('INSERT INTO people (sso_user, display_name) VALUES (?, ?)
           ON CONFLICT (sso_user) DO UPDATE SET display_name = excluded.display_name, updated_at = CURRENT_TIMESTAMP',
            [$sso, $name]);
        $_SESSION['saved_name'] = $name;
    } catch (PDOException) {
    }
}

/** "anna – Anna Andersson (anna-gh)": the username, the real name if known, and the GitHub login if given. Plain text. */
function person(string $sso, ?string $githubLogin = null): string
{
    static $names;
    if ($names === null) {
        try {
            $names = array_change_key_case(q('SELECT sso_user, display_name FROM people')->fetchAll(PDO::FETCH_KEY_PAIR));
        } catch (PDOException) {
            $names = [];
        }
    }
    $name = $names[strtolower($sso)] ?? null;
    return $sso . ($name !== null ? " – $name" : '') . ($githubLogin !== null ? " ($githubLogin)" : '');
}

/** The user's real name, or '' if not known. */
function person_name(string $sso): string
{
    return (string) (q('SELECT display_name FROM people WHERE sso_user = ?', [$sso])->fetchColumn() ?: '');
}

function team_members(int $teamId): array
{
    return q('SELECT m.*, u.github_login FROM team_members m LEFT JOIN users u USING (sso_user)
              WHERE m.team_id = ? ORDER BY m.joined_at', [$teamId])->fetchAll();
}

/** Repo name from the assignment slug and the members' SSO usernames, e.g. "lab1-alice-bob". */
function repo_name_for(string $slug, array $ssoUsers): string
{
    $name = strtolower(trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $slug . '-' . implode('-', $ssoUsers)), '-.'));
    return rtrim(substr($name, 0, 90), '-.');  // GitHub allows 100; leaves room for a -2 suffix
}

/**
 * Frees teams whose repo creation never finished (e.g. the request was killed), so they can try
 * again. A repo GitHub did create for one is left there; see README.
 */
function reset_stale_creations(): void
{
    q("UPDATE teams SET repo_name = NULL, creating_since = NULL
       WHERE repo_url IS NULL AND creating_since < datetime('now', ?)", ['-' . STALE_TEAM_MINUTES . ' minutes']);
}

/** @return list<string> the Arcada usernames a team's free slots are reserved for */
function team_reservations(int $teamId): array
{
    return q('SELECT sso_user FROM team_reservations WHERE team_id = ? ORDER BY created_at', [$teamId])->fetchAll(PDO::FETCH_COLUMN);
}

/** Splits "alice, bob" (commas, semicolons or spaces) into usernames. */
function parse_usernames(string $s): array
{
    return array_values(array_unique(array_filter(preg_split('/[\s,;]+/', trim($s)))));
}

/**
 * Reserves a free slot of the team for an Arcada username; call inside tx(). Only that student
 * can then take the slot (they still join themselves). Throws UserError if it isn't possible.
 */
function reserve_slot(array $a, array $team, string $sso, string $by): void
{
    $sso = strtolower(trim($sso));  // Arcada usernames are lowercase
    if (!preg_match('/^[A-Za-z0-9._@-]{1,64}$/', $sso)) {
        throw new UserError("“{$sso}” is not a valid Arcada username.");
    }
    $members = (int) q('SELECT COUNT(*) FROM team_members WHERE team_id = ?', [$team['id']])->fetchColumn();
    if ($members + count(team_reservations((int) $team['id'])) >= (int) $a['max_team_size']) {
        throw new UserError("No free slot left to reserve for {$sso}.");
    }
    if (q('SELECT 1 FROM team_members WHERE assignment_id = ? AND sso_user = ? COLLATE NOCASE', [$a['id'], $sso])->fetch()) {
        throw new UserError("{$sso} is already in a team for this assignment.");
    }
    try {
        q('INSERT INTO team_reservations (team_id, assignment_id, sso_user, reserved_by) VALUES (?, ?, ?, ?)',
            [$team['id'], $a['id'], $sso, $by]);
    } catch (PDOException $e) {
        throw is_duplicate_key($e) ? new UserError("A slot is already reserved for {$sso} in this assignment.") : $e;
    }
}

/** The student's team, for changing its settings: only while it has no repo. */
function my_open_team(array $a, string $sso): array
{
    $team = my_team((int) $a['id'], $sso);
    if (!$team) {
        throw new UserError('You are not in a team for this assignment.');
    }
    if ($team['repo_url'] !== null || $team['creating_since'] !== null) {
        throw new UserError('The team already has its repository; ask the teacher for changes.');
    }
    return $team;
}

/**
 * Creates a team with the student as its first member, optionally marked as looking for
 * teammates and with slots reserved for classmates. The repo is created once the team is full
 * (right away for individual assignments), or earlier when a member asks for it.
 */
function create_team(array $a, array $user, string $teamName, bool $looking = false, array $reserve = []): void
{
    $teamName = trim($teamName) === '' ? $user['sso_user'] : trim($teamName);
    if (strlen($teamName) > 100) {
        throw new UserError('Team name is too long.');
    }
    $teamId = tx(function () use ($a, $user, $teamName, $looking, $reserve): int {
        if (my_team((int) $a['id'], $user['sso_user'])) {
            throw new UserError('You are already in a team for this assignment.');
        }
        if (q('SELECT 1 FROM teams WHERE assignment_id = ? AND name = ?', [$a['id'], $teamName])->fetch()) {
            throw new UserError('A team with that name already exists.');
        }
        q('INSERT INTO teams (assignment_id, name, org, created_by, looking) VALUES (?, ?, ?, ?, ?)',
            [$a['id'], $teamName, $a['org'], $user['sso_user'], $looking ? 1 : 0]);
        $teamId = (int) db()->lastInsertId();
        q('INSERT INTO team_members (team_id, assignment_id, sso_user) VALUES (?, ?, ?)',
            [$teamId, $a['id'], $user['sso_user']]);
        // A slot reserved for this student elsewhere is no longer needed.
        q('DELETE FROM team_reservations WHERE assignment_id = ? AND sso_user = ?', [$a['id'], $user['sso_user']]);
        $team = q('SELECT * FROM teams WHERE id = ?', [$teamId])->fetch();
        foreach ($reserve as $sso) {
            if (strcasecmp($sso, $user['sso_user']) !== 0) {
                reserve_slot($a, $team, $sso, $user['sso_user']);
            }
        }
        return $teamId;
    });
    if ((int) $a['max_team_size'] <= 1) {
        create_repo($teamId);
    }
}

function join_team(array $a, array $user, int $teamId): void
{
    reset_stale_creations();
    // The write lock taken by tx() keeps concurrent joins from exceeding the size limit.
    [$team, $count] = tx(function () use ($a, $user, $teamId): array {
        $team = q('SELECT * FROM teams WHERE id = ? AND assignment_id = ?', [$teamId, $a['id']])->fetch();
        if (!$team) {
            throw new UserError('That team does not exist.');
        }
        if ($team['repo_url'] === null && $team['creating_since'] !== null) {
            throw new UserError('That team\'s repository is being created. Try again in a moment.');
        }
        $count = (int) q('SELECT COUNT(*) FROM team_members WHERE team_id = ?', [$teamId])->fetchColumn();
        $reserved = team_reservations($teamId);
        $mine = in_array(strtolower($user['sso_user']), array_map('strtolower', $reserved), true);
        // Slots reserved for others are taken; a student's own reserved slot is theirs.
        if ($count + count($reserved) - ($mine ? 1 : 0) >= (int) $a['max_team_size']) {
            throw new UserError($count >= (int) $a['max_team_size'] ? 'That team is already full.'
                : 'The free slots of that team are reserved for other students.');
        }
        try {
            q('INSERT INTO team_members (team_id, assignment_id, sso_user) VALUES (?, ?, ?)',
                [$teamId, $a['id'], $user['sso_user']]);
        } catch (PDOException $e) {
            if (is_duplicate_key($e)) {
                throw new UserError('You are already in a team for this assignment.');
            }
            throw $e;
        }
        q('DELETE FROM team_reservations WHERE assignment_id = ? AND sso_user = ?', [$a['id'], $user['sso_user']]);
        return [$team, $count + 1];
    });
    if ($team['repo_url'] !== null) {
        invite_member($teamId, $user['sso_user']);  // joined after the repo was created
    } elseif ($count >= (int) $a['max_team_size']) {
        create_repo($teamId);  // the team is now full (reserved slots are only full once taken)
    }
}

/**
 * Leaves the student's team; returns the message to show. The team is removed when its last
 * member leaves. Once the repo exists, this only works while the student has done no work in
 * it; a last member then also needs the repo to be unused, and it is deleted on GitHub.
 * If GitHub can't be read or changed, the student stays in the team.
 */
function leave_team(array $a, array $user): string
{
    $sso = $user['sso_user'];
    ignore_user_abort(true);  // finish even if the student closes the page
    $team = tx(function () use ($a, $sso): ?array {
        $team = my_team((int) $a['id'], $sso);
        if (!$team) {
            throw new UserError('You are not in a team for this assignment.');
        }
        if ($team['repo_url'] !== null) {
            return $team;  // needs GitHub calls, which run outside the transaction
        }
        if ($team['creating_since'] !== null) {
            throw new UserError('The team\'s repository is being created. Try again in a moment.');
        }
        q('DELETE FROM team_members WHERE team_id = ? AND sso_user = ?', [$team['id'], $sso]);
        q('DELETE FROM teams WHERE id = ? AND NOT EXISTS (SELECT 1 FROM team_members WHERE team_id = ?)', [$team['id'], $team['id']]);
        return null;
    });
    if ($team === null) {
        return 'You left the team.';
    }
    if ((int) $a['max_team_size'] <= 1) {
        throw new UserError('This is your own repository, so there is no team to leave. Ask the teacher for changes.');
    }
    $teamId = (int) $team['id'];
    if (has_repo_work($team, $user['github_login'])) {
        throw new UserError('You have already committed to the team\'s repository, so you can\'t leave the team yourself. Ask the teacher.');
    }
    if (array_column(team_members($teamId), 'sso_user') !== [$sso]) {
        if (remove_member($teamId, $sso, false) !== null) {
            throw new UserError('Your access to the repository could not be removed on GitHub, so you are still in the team. '
                . 'Try again, or ask the teacher.');
        }
        return 'You left the team.';
    }
    // The last member: the team goes, and so does its repo, unless someone else worked in it.
    if (has_repo_work($team)) {
        throw new UserError('The team\'s repository has commits by others, so it can\'t be removed. Ask the teacher.');
    }
    // Someone may have joined during the checks: then the repo is theirs too.
    if (array_column(team_members($teamId), 'sso_user') !== [$sso]) {
        throw new UserError('Someone just joined your team. Reload the page and try again.');
    }
    $error = delete_repo($team);
    if ($error !== null) {
        error_log("classroom: could not delete {$team['org']}/{$team['repo_name']}: $error");
        throw new UserError('The team\'s unused repository could not be deleted, so you are still in the team. Ask the teacher.');
    }
    delete_team($teamId);
    return 'You left the team, and its unused repository was deleted.';
}

/**
 * Whether work has been done in the team's repo: by the given GitHub user (a push of their own
 * to any branch, or a commit they authored on any branch, e.g. pushed by a teammate), or
 * without a login, a push by any user. Creating the repo from the template is done by the app,
 * so it doesn't count. A repo that no longer exists has no work. Throws UserError if GitHub
 * can't be read, so a failed request never looks like an unused repo.
 */
function has_repo_work(array $team, ?string $githubLogin = null): bool
{
    $org = $team['org'];
    $repo = '/repos/' . rawurlencode($org) . '/' . rawurlencode($team['repo_name']);
    try {
        [$s, $pushes] = gh($org, 'GET', "$repo/activity?per_page=100" . ($githubLogin !== null ? '&actor=' . rawurlencode($githubLogin) : ''));
        if ($s === 404) {
            return false;
        }
        if ($s !== 200) {
            throw gh_error('Could not read the repository\'s activity', $s, $pushes);
        }
        foreach ($pushes as $p) {
            if ($githubLogin !== null || ($p['actor']['type'] ?? null) === 'User') {
                return true;
            }
        }
        if ($githubLogin === null) {
            return false;
        }
        [$s, $branches] = gh($org, 'GET', "$repo/branches?per_page=100");
        if ($s !== 200) {
            throw gh_error('Could not read the repository\'s branches', $s, $branches);
        }
        $paths = [];
        foreach ($branches as $b) {
            $paths[] = "$repo/commits?per_page=1&author=" . rawurlencode($githubLogin) . '&sha=' . rawurlencode($b['commit']['sha']);
        }
        foreach ($paths ? gh_get_many($org, $paths) : [] as [$s, $commits]) {
            if ($s === 200 && $commits) {
                return true;
            }
            if ($s !== 200 && $s !== 409) {  // 409: the repo is empty
                throw gh_error('Could not read the repository\'s commits', $s, $commits);
            }
        }
        return false;
    } catch (UserError $e) {
        throw $e;
    } catch (RuntimeException $e) {
        error_log('classroom: ' . $e);
        throw new UserError('Could not check the repository on GitHub, so you are still in the team. Try again, or ask the teacher.');
    }
}

/**
 * Creates the team's repo from the template, named after the current members, and invites
 * them. The team is marked as being created in a short transaction first, so a double click
 * or two members at once can't create two repos; the GitHub calls run outside any transaction,
 * since they take seconds and SQLite allows one writer at a time. On failure the team goes
 * back to waiting, so it can try again.
 */
function create_repo(int $teamId): void
{
    ignore_user_abort(true);  // finish, or clean up, even if the student closes the page
    reset_stale_creations();
    $t = tx(function () use ($teamId): array {
        $t = q('SELECT t.*, a.slug, a.template_owner, a.template_repo FROM teams t
                JOIN assignments a ON a.id = t.assignment_id WHERE t.id = ?', [$teamId])->fetch();
        if (!$t) {
            throw new UserError('That team does not exist.');
        }
        if ($t['repo_url'] !== null) {
            throw new UserError('The repository has already been created.');
        }
        if ($t['creating_since'] !== null) {
            throw new UserError('The repository is already being created. Reload the page in a moment.');
        }
        q('UPDATE teams SET creating_since = CURRENT_TIMESTAMP WHERE id = ?', [$teamId]);
        return $t;
    });
    $org = $t['org'];
    $base = repo_name_for($t['slug'], array_column(team_members($teamId), 'sso_user'));
    try {
        // Try base, base-2, base-3, ...: reserve each name here first (the unique key settles
        // races between teams), then skip names that GitHub reports as taken.
        $repo = null;
        for ($i = 1; $repo === null; $i++) {
            if ($i > 20) {
                throw new RuntimeException("No free repository name found for $base");
            }
            $name = $i === 1 ? $base : "$base-$i";
            try {
                q('UPDATE teams SET repo_name = ? WHERE id = ?', [$name, $teamId]);
            } catch (PDOException $e) {
                if (is_duplicate_key($e)) {
                    continue;
                }
                throw $e;
            }
            [$s, $body] = gh($org, 'POST', '/repos/' . rawurlencode($t['template_owner']) . '/' . rawurlencode($t['template_repo']) . '/generate', [
                'owner' => $org,
                'name' => $name,
                'private' => true,
            ]);
            if ($s === 201) {
                $repo = $body;
            } elseif (!($s === 422 && str_contains(json_encode($body), 'already exists'))) {
                throw gh_error('Could not create the repository', $s, $body);
            }
        }
        q('UPDATE teams SET repo_name = ?, repo_url = ?, creating_since = NULL WHERE id = ?',
            [$repo['name'], $repo['html_url'], $teamId]);
    } catch (Throwable $e) {
        q('UPDATE teams SET repo_name = NULL, creating_since = NULL WHERE id = ?', [$teamId]);
        if ($e instanceof UserError || $e instanceof PDOException || !$e instanceof RuntimeException) {
            throw $e;
        }
        error_log('classroom: ' . $e);
        throw new UserError($e->getMessage() . '. Try again, or contact the teacher if it keeps failing.');
    }
    // Read after repo_url is set, so a member who joined meanwhile is invited here or by join_team.
    foreach (team_members($teamId) as $m) {
        if ($m['invite_status'] !== 'invited') {
            invite_member($teamId, $m['sso_user']);
        }
    }
}

/**
 * Adds the member's GitHub account as a collaborator (push access), which sends them an
 * invitation. Records the outcome on the membership row; returns true on success.
 */
function invite_member(int $teamId, string $sso): bool
{
    $row = q('SELECT t.org, t.repo_name, u.github_login FROM teams t, users u
              WHERE t.id = ? AND t.repo_url IS NOT NULL AND u.sso_user = ?', [$teamId, $sso])->fetch();
    $error = 'Student has no linked GitHub account';
    if ($row) {
        $path = '/repos/' . rawurlencode($row['org']) . '/' . rawurlencode($row['repo_name'])
            . '/collaborators/' . rawurlencode($row['github_login']);
        // A freshly generated repo may not be ready yet (404), so retry a few times.
        for ($i = 0; $i < 4; $i++) {
            try {
                [$s, $body] = gh($row['org'], 'PUT', $path, ['permission' => 'push']);
            } catch (RuntimeException $e) {
                // Token or network failure: record it, so the retry button picks it up.
                $error = $e->getMessage();
                break;
            }
            if ($s === 201 || $s === 204) {
                $error = null;
                break;
            }
            $error = "HTTP $s: " . ($body['message'] ?? 'no message');
            if ($s !== 404) {
                break;
            }
            sleep(2);
        }
    }
    q('UPDATE team_members SET invite_status = ?, invite_error = ? WHERE team_id = ? AND sso_user = ?',
        [$error === null ? 'invited' : 'failed', $error === null ? null : substr($error, 0, 255), $teamId, $sso]);
    return $error === null;
}

/**
 * Removes a student from a team: on GitHub (collaborator access and any pending invitation)
 * and in the app. Returns the GitHub error, if any. With $force, the app side happens even
 * then, so the student is free to join another team and the admin fixes GitHub by hand;
 * without it, the student stays in the team.
 */
function remove_member(int $teamId, string $sso, bool $force = true): ?string
{
    $row = q('SELECT t.org, t.repo_name, t.repo_url, u.github_id, u.github_login, m.invite_status
              FROM team_members m JOIN teams t ON t.id = m.team_id LEFT JOIN users u ON u.sso_user = m.sso_user
              WHERE m.team_id = ? AND m.sso_user = ?', [$teamId, $sso])->fetch();
    if (!$row) {
        return null;
    }
    $error = null;
    if ($row['repo_url'] !== null && $row['github_login'] !== null && $row['invite_status'] === 'invited') {
        $repo = '/repos/' . rawurlencode($row['org']) . '/' . rawurlencode($row['repo_name']);
        try {
            [$s, $body] = gh($row['org'], 'DELETE', "$repo/collaborators/" . rawurlencode($row['github_login']));
            if ($s !== 204 && $s !== 404) {
                throw gh_error('Could not remove the collaborator', $s, $body);
            }
            [$s, $invites] = gh($row['org'], 'GET', "$repo/invitations?per_page=100");
            if ($s !== 200) {
                throw gh_error('Could not list the invitations', $s, $invites);
            }
            foreach ($invites as $inv) {
                if (($inv['invitee']['id'] ?? null) === $row['github_id']) {
                    [$s, $body] = gh($row['org'], 'DELETE', "$repo/invitations/{$inv['id']}");
                    if ($s !== 204) {
                        throw gh_error('Could not cancel the invitation', $s, $body);
                    }
                }
            }
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
    if ($error === null || $force) {
        q('DELETE FROM team_members WHERE team_id = ? AND sso_user = ?', [$teamId, $sso]);
    }
    return $error;
}

/** Deletes the team's repo on GitHub; returns the error, if any. An already missing repo counts as deleted. */
function delete_repo(array $team): ?string
{
    try {
        [$s, $body] = gh($team['org'], 'DELETE', '/repos/' . rawurlencode($team['org']) . '/' . rawurlencode($team['repo_name']));
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return $s === 204 || $s === 404 ? null : "HTTP $s: " . ($body['message'] ?? 'no message');
}

/** Removes a team and its memberships from the app only; its repo stays on GitHub. */
function delete_team(int $teamId): void
{
    q('DELETE FROM teams WHERE id = ?', [$teamId]);
}

/**
 * Compares the assignment's teams with GitHub, without changing anything. Finds deleted,
 * moved and renamed repos, members no longer on their repo (neither collaborator nor
 * invited), and expired invitations. Throws if GitHub can't be read, so a failed request
 * never looks like a removal.
 * @return list<array{type:string,team_id:int,sso_user?:string,repo_name?:string,repo_url?:string,text:string}>
 */
function github_differences(array $a): array
{
    $teams = q('SELECT * FROM teams WHERE assignment_id = ? AND repo_url IS NOT NULL ORDER BY name', [$a['id']])->fetchAll();
    $paths = [];
    foreach ($teams as $t) {
        $repo = '/repos/' . rawurlencode($t['org']) . '/' . rawurlencode($t['repo_name']);
        $paths["{$t['id']}:repo"] = $repo;
        $paths["{$t['id']}:collab"] = "$repo/collaborators?affiliation=all&per_page=100";
        $paths["{$t['id']}:inv"] = "$repo/invitations?per_page=100";
    }
    $res = $paths ? gh_get_many($a['org'], $paths) : [];

    $diffs = [];
    foreach ($teams as $t) {
        $id = (int) $t['id'];
        [$s, $repo] = $res["$id:repo"];
        if ($s === 404) {
            $diffs[] = ['type' => 'team_gone', 'team_id' => $id, 'text' => "Repo {$t['repo_name']} no longer exists: remove the team “{$t['name']}”."];
            continue;
        }
        if ($s !== 200) {
            throw gh_error("Could not read repo {$t['repo_name']}", $s, $repo);
        }
        if (strcasecmp($repo['owner']['login'], $t['org']) !== 0) {
            $diffs[] = ['type' => 'team_gone', 'team_id' => $id, 'text' => "Repo {$t['repo_name']} was moved to {$repo['full_name']}: remove the team “{$t['name']}”."];
            continue;
        }
        if ($repo['name'] !== $t['repo_name']) {
            $diffs[] = ['type' => 'renamed', 'team_id' => $id, 'repo_name' => $repo['name'], 'repo_url' => $repo['html_url'],
                'text' => "Repo {$t['repo_name']} was renamed to {$repo['name']}."];
        }
        foreach (['collab', 'inv'] as $k) {
            if ($res["$id:$k"][0] !== 200) {
                throw gh_error("Could not read the collaborators of {$t['repo_name']}", ...$res["$id:$k"]);
            }
        }
        $collaborators = array_column($res["$id:collab"][1], 'id');
        $expired = [];  // invitee id => invitation expired
        foreach ($res["$id:inv"][1] as $inv) {
            if (isset($inv['invitee']['id'])) {
                $expired[$inv['invitee']['id']] = (bool) ($inv['expired'] ?? false);
            }
        }
        foreach (team_members($id) as $m) {
            $ghId = q('SELECT github_id FROM users WHERE sso_user = ?', [$m['sso_user']])->fetchColumn();
            if ($m['invite_status'] !== 'invited' || $ghId === false || in_array($ghId, $collaborators, true)) {
                continue;
            }
            $who = person($m['sso_user'], $m['github_login']);
            if (!isset($expired[$ghId])) {
                $diffs[] = ['type' => 'member_gone', 'team_id' => $id, 'sso_user' => $m['sso_user'],
                    'text' => "$who no longer has access to {$repo['name']}: remove them from “{$t['name']}”."];
            } elseif ($expired[$ghId]) {
                $diffs[] = ['type' => 'invite_expired', 'team_id' => $id, 'sso_user' => $m['sso_user'],
                    'text' => "The invitation of $who to {$repo['name']} expired: mark it failed, so Retry sends a new one."];
            }
        }
    }
    return $diffs;
}

/** Applies github_differences() to the app's database. */
function apply_github_differences(array $diffs): void
{
    foreach ($diffs as $d) {
        match ($d['type']) {
            'team_gone' => delete_team($d['team_id']),
            'renamed' => q('UPDATE teams SET repo_name = ?, repo_url = ? WHERE id = ?', [$d['repo_name'], $d['repo_url'], $d['team_id']]),
            'member_gone' => q('DELETE FROM team_members WHERE team_id = ? AND sso_user = ?', [$d['team_id'], $d['sso_user']]),
            'invite_expired' => q("UPDATE team_members SET invite_status = 'failed', invite_error = 'Invitation expired'
                                   WHERE team_id = ? AND sso_user = ?", [$d['team_id'], $d['sso_user']]),
        };
    }
}

/** @return array{0:int,1:int} [succeeded, failed] */
function retry_failed_invites(int $assignmentId): array
{
    $ok = $failed = 0;
    $rows = q("SELECT m.team_id, m.sso_user FROM team_members m JOIN teams t ON t.id = m.team_id
               WHERE m.assignment_id = ? AND m.invite_status <> 'invited' AND t.repo_url IS NOT NULL",
        [$assignmentId])->fetchAll();
    foreach ($rows as $r) {
        invite_member((int) $r['team_id'], $r['sso_user']) ? $ok++ : $failed++;
    }
    return [$ok, $failed];
}

/** At most this many pages of 100 commits are read per repo for the commit statistics. */
const STATS_MAX_PAGES = 20;

const STATS_QUERY = <<<'GRAPHQL'
query ($owner: String!, $name: String!, $after: String) {
  repository(owner: $owner, name: $name) {
    defaultBranchRef {
      target {
        ... on Commit {
          history(first: 100, after: $after) {
            pageInfo { hasNextPage endCursor }
            nodes {
              additions
              deletions
              committedDate
              messageHeadline
              parents { totalCount }
              author { name email user { databaseId } }
            }
          }
        }
      }
    }
  }
}
GRAPHQL;

/**
 * The commits on the default branch of each of the assignment's repos, newest first, read
 * from GitHub. A repo that can't be read gets an error instead, so it never looks unused.
 * @return array<int,array{error:?string,truncated:bool,commits:list<array>}> by team id
 */
function repo_commits(array $a): array
{
    $teams = q('SELECT id, org, repo_name FROM teams WHERE assignment_id = ? AND repo_url IS NOT NULL', [$a['id']])->fetchAll();
    $out = $pending = [];
    foreach ($teams as $t) {
        $out[(int) $t['id']] = ['error' => null, 'truncated' => false, 'commits' => []];
        $pending[(int) $t['id']] = ['owner' => $t['org'], 'name' => $t['repo_name'], 'after' => null];
    }
    for ($page = 1; $pending; $page++) {
        $next = [];
        foreach (gh_graphql_many($a['org'], STATS_QUERY, $pending) as $id => [$s, $body]) {
            if ($s !== 200 || !isset($body['data']['repository'])) {
                $out[$id]['error'] = $body['errors'][0]['message'] ?? $body['message'] ?? ($s ? "HTTP $s" : 'network error');
                continue;
            }
            $history = $body['data']['repository']['defaultBranchRef']['target']['history'] ?? null;
            if ($history === null) {
                continue;  // empty repo
            }
            array_push($out[$id]['commits'], ...$history['nodes']);
            if ($history['pageInfo']['hasNextPage']) {
                if ($page < STATS_MAX_PAGES) {
                    $next[$id] = ['after' => $history['pageInfo']['endCursor']] + $pending[$id];
                } else {
                    $out[$id]['truncated'] = true;
                }
            }
        }
        $pending = $next;
    }
    return $out;
}

/**
 * Commit statistics per team and member for the assignment's repos. Counts the commits on the
 * default branch, without merge commits and without the initial commit from the template (a
 * commit without parents that no member authored). Commits are matched to members by the GitHub
 * account of the commit's author; the rest, e.g. made with an email address GitHub doesn't know,
 * are collected under "other" with their author names.
 * @param ?array $commits repo_commits() result, for tests
 * @return array<int,array{error:?string,truncated:bool,commits:int,last:?array{date:string,message:string},
 *     members:array<string,array{commits:int,additions:int,deletions:int,last:?string}>,
 *     other:array{commits:int,additions:int,deletions:int,last:?string,authors:array<string,int>}}> by team id
 */
function commit_stats(array $a, ?array $commits = null): array
{
    $zero = ['commits' => 0, 'additions' => 0, 'deletions' => 0, 'last' => null];
    $members = $byGithubId = [];
    $rows = q('SELECT m.team_id, m.sso_user, u.github_id FROM team_members m LEFT JOIN users u USING (sso_user)
               WHERE m.assignment_id = ? ORDER BY m.joined_at', [$a['id']])->fetchAll();
    foreach ($rows as $r) {
        $members[(int) $r['team_id']][$r['sso_user']] = $zero;
        if ($r['github_id'] !== null) {
            $byGithubId[(int) $r['team_id']][(int) $r['github_id']] = $r['sso_user'];
        }
    }
    $stats = [];
    foreach ($commits ?? repo_commits($a) as $id => $repo) {
        $st = ['error' => $repo['error'], 'truncated' => $repo['truncated'], 'commits' => 0, 'last' => null,
            'members' => $members[$id] ?? [], 'other' => $zero + ['authors' => []]];
        foreach ($repo['commits'] as $c) {
            $sso = $byGithubId[$id][$c['author']['user']['databaseId'] ?? 0] ?? null;
            $parents = $c['parents']['totalCount'];
            if ($parents > 1 || ($parents === 0 && $sso === null)) {
                continue;
            }
            $st['commits']++;
            $st['last'] ??= ['date' => $c['committedDate'], 'message' => $c['messageHeadline']];
            if ($sso !== null) {
                $who = &$st['members'][$sso];
            } else {
                $who = &$st['other'];
                $author = trim(($c['author']['name'] ?? '') . ' <' . ($c['author']['email'] ?? '') . '>');
                $who['authors'][$author] = ($who['authors'][$author] ?? 0) + 1;
            }
            $who['commits']++;
            $who['additions'] += $c['additions'];
            $who['deletions'] += $c['deletions'];
            $who['last'] ??= $c['committedDate'];
            unset($who);
        }
        $stats[$id] = $st;
    }
    return $stats;
}
