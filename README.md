# Klassrum

A minimal replacement for GitHub Classroom's repo provisioning. Students open an assignment's join link, connect their GitHub account, and either create a team or join an existing one. Once the team is complete, the app generates a **private** repo in the assignment's GitHub org (one org per student group) from the assignment's template repo, and each team member gets a push-access invitation. After that, everything is managed on GitHub.

Requires PHP 8.1+ with `pdo_sqlite` (SQLite 3.37+), `curl` and `openssl`, and SSO that sets `$_SERVER['REMOTE_USER']`. Data is stored in a single SQLite file. It has no other dependencies.

## 1. Deploy

1. Clone the repo to the server, e.g. `git clone https://github.com/welandfr/klassrum.git ~/public_html/classroom`, inside the SSO-protected area. The `.htaccess` files block `.git/`, `dev/` and `bin/`.
2. Create `~/classroom-config/`, one level above `public_html`, writable by the web server. It holds the config and the database.
3. Copy `config/.env.example` to `~/classroom-config/.env` and set `ADMINS` to your SSO username (comma-separate several).
   - The database is `classroom.sqlite` in the same directory unless `DB_PATH` says otherwise. SQLite also creates `-wal` and `-shm` files next to it, so the directory itself must be writable, not just the file.
   - If `~/classroom-config/` doesn't exist, `config/` inside the app is used. Avoid that: files in the web root are only protected by `.htaccess`, and the database and `.env` could be downloaded if the server ignores it.
   - `dev/check.php` checks the server: which user PHP runs as, writability and filesystem of `~/classroom-config/`, SQLite locking, and outbound HTTPS. `dev/` is blocked by `dev/.htaccess`: to run the check, delete that file for a moment and restore it with `git checkout dev/.htaccess`.
   - Real environment variables (e.g. Apache `SetEnv`) override `.env` values.
   - Until this is done, the admin pages show these instructions.

## 2. Create the GitHub App

One app serves all group orgs. Create it under one of the orgs (or your user account): **Settings → Developer settings → GitHub Apps → New GitHub App**

- **Homepage URL**: `https://<host>/~<you>/classroom/`
- **Callback URL**: `https://<host>/~<you>/classroom/oauth.php` (also shown on the settings page)
- **Webhook**: uncheck *Active*
- **Repository permissions**: *Administration*: Read and write · *Contents*: Read-only · *Metadata*: Read-only
- **Organization permissions**: *Members*: Read-only, so teachers can only use orgs they own. Optionally *Administration*: Read-only, which lets the app check each org's base permission. When you add a permission to an existing app, each org where it is installed must accept it (org **Settings → GitHub Apps**, or the email GitHub sends to the org owners).
- **Where can this app be installed**: Any account. The app only acts on orgs where it is installed.

After creating it, note the **Client ID**, generate a **client secret**, and generate a **private key** (.pem). Then use **Install App** to install it on each group's org with *All repositories*. For a new group, install it on that org and it appears in the assignment form.

## 3. Org settings

For each group org:


- **Member privileges → Base permissions: No permission.** Students are added as outside collaborators to their own repos only. Any org members (e.g. TAs) would otherwise see every repo.
- **Member privileges → Repository creation**: disable for members.
- Teachers should be org **owners**, which gives them access to all repos.
- If invitations fail with HTTP 403/422, check **Member privileges → Repository invitations**. Inviting outside collaborators must not be restricted in a way that blocks the app.

## 4. Configure the app

Open `https://<host>/~<you>/classroom/admin/settings.php`:

1. Check that the database shows its path without errors. The first request creates the tables; if a migration shows as pending, **Run pending migrations** shows why.
2. Enter the Client ID, client secret and private key, then click **Save and test connection**. It lists the orgs the app is installed on.

## 5. Assignments

On the **Admin → New assignment** page:

- **GitHub organization**: one of the orgs the app is installed on. It can't be changed once teams exist.
- **Template**: a repo marked as a template (repo *Settings → Template repository*), given as `owner/repo` or its URL. It can be any public template, or a private one in the chosen org.
- **Slug**: repo name prefix, unique within the org. Repos are named after the members' SSO usernames in join order, `<slug>-<user1>-<user2>…`, with `-2`, `-3`, … appended if the name is taken.
- **Max team size**: use 1 for individual work; the repo is then created right away. For larger teams, the repo is created when the team is full, or earlier when any member clicks **Our team is ready – create the repository** (or the admin clicks **Create repo**). Students can still join a team with a repo if it isn't full; they are invited, but the repo name doesn't change.
- **Open**: untick to stop new teams and joins. An assignment without teams can also be deleted on its page (**Delete assignment**); one with teams can only be closed.

To reuse an assignment, e.g. for next year's group org, use **copy** on the admin page or **Copy to a new assignment** on its page: it opens the form prefilled with its settings (not its teams).

Share the join link it shows. The assignment page lists teams, repos and members, and has a **Retry failed invitations** button. A typical cause of failed invitations is GitHub not having the repo ready yet.

- **remove** (next to a member) removes the student from the team, and from the repo on GitHub, including a pending invitation. They can then create or join another team. For a team's last member, the dialog also offers to delete the repo on GitHub, which removes the team too.
- **Delete team** removes the team from the app only. The repo stays on GitHub, and the members can create or join another team.
- **Show commit statistics** reads the commits of every repo from GitHub: how many repos have commits after the initial one, and per member the number of commits, lines added and removed, and the last commit date, plus each team's last commit message. It counts the default branch only, without merge commits and the template's initial commit. Commits are matched to members by GitHub account; those made with an email address that isn't added to the author's GitHub account are listed as **Other authors**. **CSV per student** and **CSV per team** download them with one row per student (with the team's name) or one row per team (with its members' names in one column).
- **Download clone script** gives `<slug>-clone.sh`. Run it on your own computer (`sh <slug>-clone.sh`, on Windows in Git Bash): it clones every repo over SSH into a `<slug>/` folder, and updates the ones already cloned when run again. It uses your own GitHub access, so you need an SSH key on your GitHub account.
- **Changed on GitHub**: each time the page opens, it compares the teams with GitHub (read-only) and lists repos that were deleted, renamed or moved, members who no longer have access, and expired invitations (GitHub invitations expire after 7 days). **Update the app to match** applies them; an expired invitation becomes "failed", so **Retry failed invitations** sends a new one.

## Automatic deploys

A cron job on the server can pull every pushed commit (`crontab -e`, with the path to your checkout):

```
* * * * * cd ~/public_html/classroom && git pull -q --ff-only
```

It is silent when there is nothing to do, so cron only mails output when something failed. The checkout must have no local changes, and its remote must be the HTTPS URL (`git remote set-url origin https://github.com/welandfr/klassrum.git`) so pulling needs no key. The first request after a deploy applies its migrations. The About panel shows the deployed commit.

## Teachers and main admins

Everyone whose SSO login has the role `teacher` (`MELLON_arcadaRole_*`) gets the **Teacher** pages. A teacher only sees their own assignments, and the students in them. They can create assignments in the orgs where the app is installed and their linked GitHub account is an owner, so they connect their GitHub account first. A teacher can unlink a student's GitHub account unless the student is also in another teacher's assignment.

The users in `ADMINS` are main admins: teachers who also have the settings page, and a list of linked accounts that are in no assignment. Assignments from before teachers had their own space belong to the first user in `ADMINS`.

## Database migrations

Schema changes live in `migrations/` as `NNN_description.sql` (e.g. `002_add_due_date.sql`). Each file is applied once, in name order, and recorded in the `schema_migrations` table. Separate statements with a `;` at the end of a line. Never edit a migration that has been applied in production; add a new one instead.

- **Production**: the first request after a deploy applies pending migrations. A failing one is logged to the web server's error log and changes nothing, since each migration runs in one transaction; admin pages then show a "migrations pending" banner, and **Run pending migrations** on the settings page shows the error. `php bin/migrate.php` does the same from the command line, if the CLI PHP has `pdo_sqlite`.
- **Development** (PHP's built-in server with `DB_IS_DEV=1` in `.env`): pending migrations are applied on every page load. **Reset database** on the settings page drops all tables, including the GitHub settings, and re-runs every migration. Use it after editing an already-applied migration. Without `DB_IS_DEV=1`, e.g. when developing against the production database, the dev server doesn't apply migrations by itself and has no reset button; migrations only run from the button.

## Local development

```
php -S 0.0.0.0:8000 -t . dev/router.php
```

The router stands in for SSO: requests run as `dev` (or `$DEV_USER`), and `?as=<user>` switches user. Under the built-in server the app uses `http://` URLs and a non-`Secure` session cookie.

Create `config/.env` (gitignored) with `ADMINS=dev`. The dev database is then `config/classroom.sqlite` (gitignored); add `DB_IS_DEV=1` if it is disposable (see Database migrations).

## Notes

- `howto.php` is a step-by-step guide for students, linked from the start page, and `admin/guide.php` one for teachers (org setup, app installation, assignments). Their screenshots in `howto/` were taken from the app with example data, and from GitHub; retake them if the pages change a lot.

- Students must accept the GitHub invitation (`<repo-url>/invitations`) before the repo is visible to them.
- When creating a team (or later, until its repo exists), students can mark it as **looking for teammates** (highlighted and listed first in the join list) and **reserve slots** for classmates' Arcada usernames: only that student can take the slot. The repo is only auto-created once reserved students have joined. Admins see and can remove reservations on the assignment page.
- Each student can be in one team per assignment. Members can leave a team themselves while it has no repo, and after that as long as they haven't pushed or authored any commits in it (checked on GitHub; their access is removed). The last one to leave removes the team; its repo is deleted too, unless someone else has pushed to it, in which case leaving is refused. Otherwise only the admin can remove them. Changes made on GitHub (removed collaborators, deleted or renamed repos) show up on the assignment page; see Assignments.
- Creating a repo marks the team in the database first, then calls GitHub outside any transaction, because SQLite allows one writer at a time. While that runs, the team is shown as "being created" and can't be joined. If it fails, the team goes back to waiting and can try again. If the request dies halfway, that happens after 10 minutes; a repo GitHub did create stays in the org, and the retry gets the next name (`-2`).
- Back up the database with `sqlite3 classroom.sqlite ".backup backup.sqlite"` rather than copying the file while the app runs.
- A student who re-links a different GitHub account keeps their existing memberships. Invitations already sent stay with the old account. The admin page lists all linked users, and **unlink** removes a link (e.g. a wrong account); the student then connects again.

## License

Copyright (C) 2026 Fredrik Welander. Klassrum is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version. See [LICENSE](LICENSE).
