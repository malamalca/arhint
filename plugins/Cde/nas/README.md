# Synology permission synchronization

The scheduled task initiates both connections to Arhint over HTTPS. Arhint receives a verification status for each linked username and a result for each project. No DSM administrator password, SSH access or inbound NAS service is needed. This task does not create DSM users.

## Before the first run

- Use a separate test project, a normal DSM user and an administrator who can undo ACL changes. Record the original permissions and take a backup. Check that the NAS has Python 3.7 or later, Linux /proc, and the DSM utilities synowebapi, synogroup and synoacltool. The task checks for these in /usr/syno/bin and /usr/syno/sbin. DSM tool output and empty-group support vary by version. Treat any failed check as a deployment blocker.
- Confirm the NAS can reach Arhint using a trusted HTTPS certificate and that its clock is correct. If using a reverse proxy, forward X-Cde-Token privately, have the trusted proxy set HTTPS for PHP and disable caching on /cde/sync/. Never log this header. Use a private network where possible.
- Use a share with [DSM Windows ACL permissions](https://kb.synology.com/en-me/DSM/tutorial/How_to_manage_ACL_settings_on_your_Synology_NAS). Enable [Hide sub-folders and files from users without permissions](https://kb.synology.com/index.php/en-us/DSM/help/DSM/AdminCenter/file_share_create?version=7). Check existing user, group and inherited rules on the tree. Other grants can expose files independently. Explicit denies can block CDE. The agent checks common broad grants on discipline folders but cannot audit every effective permission.
- Allow SMB and navigation to the configured company root, including the share above it. For /volume1/CDE/ArhimDoo, configure navigation on CDE separately. Avoid inherited read/write for all users. Keep the File Station service account separate. Keep ordinary users from renaming or replacing project, stage and discipline directories.
- In Arhint, run `bin/cake migrations migrate -p Cde` when deploying on another server. In the project gear → **Team and permissions**, link the exact DSM username including capitalization and choose **Include in this SMB plan** for your test user.

## Install on the NAS

Before linking a project under a year folder, update the installed `cde_sync.py` from this package. Keep the existing configuration and state. The company root stays the same. For a path such as `_p2026/Building`, the agent grants navigation on the year folder without inheritance. Only the assigned WIP discipline receives write access.

Use one private directory per company. The [DSM CLI](https://global.download.synology.com/download/Document/Software/DeveloperGuide/Firmware/DSM/All/enu/Synology_DiskStation_Administration_CLI_Guide.pdf#page=7) requires superuser privileges for group administration. As a DSM administrator, install the reviewed script and the edited config in a root-owned directory outside all shared folders, such as /volume1/@arhint-cde. Use mode 0700 for the directory and 0600 for the files. Never execute a task as root from a folder writable by collaborators. Do not copy the files through a project WIP directory.

Copy config.example.json to config.json. Set the following values.

- **portal** is the Arhint HTTPS base URL reachable from the NAS. Include a deployment subdirectory if applicable. Do not use localhost, a login URL or the DSM address.
- **company** is the UUID from the project's `Cde.roots` setting.
- **root** is the exact DSM volume path corresponding to that root. Verify the volume number in File Station. For a configured root of /CDE/ArhimDoo on volume 1, use /volume1/CDE/ArhimDoo.
- **stages** lists the permitted directory names on this NAS.
- **protected** lists the actual File Station service username and other service accounts to exclude. DSM administrators, built-in admin, guest and root are also excluded. Use a separate regular DSM account if your Arhint administrator also administers DSM.

In DSM Control Panel → Task Scheduler create a user-defined script task running as root. Use your installed Python 3 executable. Run the following **once** to initialize private state.

```sh
python3 -I /volume1/@arhint-cde/cde_sync.py /volume1/@arhint-cde/config.json --init
```

Copy the printed SHA-256 digest to the existing Cde section of Arhint's private config/app_local.php. Use the same company UUID as above. Keep the original token and sync-state.json only on the NAS. Back up this private file securely. It records ownership of each group by name and GID and pins verified DSM user IDs to their links.

```php
'syncKeys' => [
    'your-company-uuid' => 'paste-the-64-character-hash-here',
],
```

## Verify and activate

1. Replace the initialization command with the command below and run it manually. Without --apply the task verifies local users directly against DSM, previews group and ACL changes and posts a report. It only writes task state and the Arhint report.
2. Reload the permissions page. Verify the usernames, proposed folders and groups. Correct any errors before proceeding. A current successful report is required for activation and expires after five minutes. A disabled project in an applying task also receives a preview of proposed access.
3. Select **Enable automatic SMB updates** on the test project. Append `--apply` to the command below and run once. Only enabled projects grant rights. Disabling a previously enabled project requests withdrawal on the next applying run.
4. Sign in through a fresh SMB session as the test user. Confirm read and write inside the assigned discipline and denial by direct path for other projects, stages, disciplines and protected folders. Test pre-existing and newly created files. Remove the assignment, run again, reconnect and verify revocation. Check the report and DSM task output. Schedule the applying command every minute after these checks.

```sh
python3 -I /volume1/@arhint-cde/cde_sync.py /volume1/@arhint-cde/config.json
```

The agent pulls GET /cde/sync/exchange/{company} and posts only versioned reports to the same URL. It never follows redirects. A stale report is rejected. Each run reads current assignments, including inactive projects and disabled accounts. Temporary failures may leave the last successful permissions or partial changes. A failed username check excludes that account from grants. Investigate errors promptly and repeat the task after fixing them. Existing SMB sessions and local copies can outlive a permission change.

## Scope and recovery

A project with an invalid location is reported as an error with no grants, provided that at least one other project in the company is valid. If every project is invalid, for example after a mistyped File Station URL or company root, Arhint returns no plan and existing access stays unchanged. Correct the configuration, or withdraw access before an intended move. A group whose stage is absent from the local `stages` allowlist cannot receive grants. In apply mode the agent retires its previous access and continues processing other groups. Malformed paths, invalid identities and mismatched company or share still fail validation. A missing, already retired group is skipped. Other retirement errors are reported after processing the remaining groups.

Each project, stage and discipline path has a deterministic CDE group. Managers use the same groups as contributors, across all enabled disciplines of their assigned stages. The task adds non-inheriting navigation rules inside the company root and inheriting read/write rules only on active discipline WIP folders. It never grants permission to change ACLs or take ownership. Portal access to loose WIP files is separate. The task does not reset inheritance, change owners, rewrite file ACLs, configure Synology Drive or disconnect existing SMB sessions.

To stop managed access, choose **Disable sync and withdraw managed access** and keep the applying task running until the withdrawal is confirmed. Verify the ACLs and group membership on DSM before stopping the schedule or removing the key. Switching to preview or deleting the token alone leaves existing access in place. The task empties obsolete groups and removes its explicit folder rules. It retains empty groups to avoid reusing their identifiers. Never manually repurpose these groups.

If DSM reports a changed UID, confirm the new identity before unlinking and relinking the user. If state is lost, a GID changes or an unmanaged group has the same name, the task refuses to take it over. Restore the private state backup and check the groups and folder ACLs in DSM. If access must be withdrawn immediately while the agent is unavailable, a NAS administrator should remove affected CDE group memberships and terminate affected sessions in DSM.

## Read-only checks of protected folders

The updated agent reads the folder ACL of each linked project’s `_CDE_STORAGE` and the configured stages’ `02_SHARED` and `03_PUBLISHED` in preview and apply modes. It never writes ACLs on these paths. Update the agent script in its private directory while retaining the existing configuration, credentials and state. Add any new stage folder names to the local `stages` allowlist. Keep `protected` limited to trusted service users that may write protected content.

The report distinguishes potential conflicting grants, no conflicting grant detected, and unverified checks. A missing folder, unexpected rule format, unsupported command or unavailable agent is not a pass. Review inherited rules and overrides on individual files, group membership, share-level permissions, ownership and effective SMB access independently. The agent checks folder rules and does not impersonate users. Test with a normal projectant and a site-only user before relying on the result. Shared and Published are application-write only. Site-only users must not have direct access to a mixed-purpose SMB release folder.
