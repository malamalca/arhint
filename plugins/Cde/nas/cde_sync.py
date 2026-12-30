"""Run from a private directory on DSM. No third-party Python packages required."""
import argparse
import datetime
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import stat
import subprocess
import sys
import time
import urllib.request
import uuid


def require(condition, message):
    if not condition:
        raise ValueError(message)


def component(value):
    require(isinstance(value, str) and value and value == value.strip()
            and value[0] not in '.#@~' and not value.endswith('.')
            and not re.search(r'[\x00-\x1f\x7f"<>:|?*/\\]', value), 'Invalid folder component')
    return value


def identifier(value):
    require(str(uuid.UUID(value)) == value, 'Invalid identifier')
    return value


def checked_path(root, relative):
    """Check all ancestors, including the share. Refuse symlinks even inside the root."""
    path = root.joinpath(*[component(s) for s in relative.split('/')]) if relative else root
    require(path.is_absolute() and os.path.realpath(path) == str(path), 'Unexpected link or path')
    return path


def run(tool, *args, pass_fds=()):
    binary = next((base + tool for base in ('/usr/syno/bin/', '/usr/syno/sbin/')
                   if os.access(base + tool, os.X_OK)), None)
    require(binary, 'Missing DSM utility: ' + tool)
    result = subprocess.run([binary, *args], stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                            encoding='utf-8', timeout=30, check=False, pass_fds=pass_fds, env={
                                'PATH': '/usr/syno/bin:/usr/bin:/bin', 'LC_ALL': 'C'})
    require(result.returncode == 0, tool + ' failed (' + str(result.returncode) + ')')
    return result.stdout


class DSM:
    def identity(self, name, protected):
        import grp
        import pwd
        if (not re.fullmatch(r'[\w][\w.@ -]*', name) or len(name.encode()) > 64
                or name.casefold() in protected):
            return 'blocked', None
        try:
            account = pwd.getpwnam(name)
        except KeyError:
            return 'missing', None
        if (account.pw_name != name or account.pw_uid < 1024 or
                grp.getgrnam('administrators').gr_gid in os.getgrouplist(name, account.pw_gid)):
            return 'blocked', None
        # A local user record and its UID must agree with DSM's live user service.
        output = run('synowebapi', '--exec', 'api=SYNO.Core.User', 'version=1', 'method=get',
                     'type=local', 'name=' + json.dumps(name, ensure_ascii=False), 'additional=["expired"]')
        data = json.loads(output[output.index('{'):])
        users = data.get('data', {}).get('users', [])
        require(data.get('success') is True and len(users) == 1, 'DSM user lookup failed')
        user = users[0]
        if user.get('name') != name or user.get('uid') != account.pw_uid:
            return 'changed', None
        expiry = user.get('expired')
        if expiry != 'normal':
            if not isinstance(expiry, str) or not re.fullmatch(r'\d{4}/\d{1,2}/\d{1,2}', expiry):
                return 'blocked', None
            if datetime.datetime.strptime(expiry, '%Y/%m/%d').date() <= datetime.date.today():
                return 'blocked', None
        return 'verified', account.pw_uid

    def group(self, name):
        import grp
        try:
            entry = grp.getgrnam(name)
        except KeyError:
            return None
        require(entry.gr_name == name and entry.gr_gid > 0, 'Unexpected group')
        return entry.gr_gid, set(entry.gr_mem)

    def create(self, name):
        run('synogroup', '--add', name)
        group = self.group(name)
        require(group and not group[1], 'Group creation not confirmed')
        return group[0]

    def members(self, name, gid, wanted):
        current = self.group(name)
        require(current and current[0] == gid, 'Managed GID changed')
        if current[1] != wanted:
            if not current[1] and wanted:
                # Require support for clearing an empty group before assigning the first user.
                run('synogroup', '--member', name)
            run('synogroup', '--member', name, *sorted(wanted))
            require(self.group(name) == (gid, wanted), 'Group membership not confirmed')

    def rules(self, fd, name, check_broad=False):
        output = run('synoacltool', '-get', '/proc/self/fd/' + str(fd), pass_fds=(fd,))
        require('ACL version:' in output or 'Archive:' in output, 'Expected a DSM ACL folder')
        entries = []
        for line in output.splitlines():
            broad = re.search(r'\]\s+(?:group:users|everyone:[^:]*|authenticated_user:[^:]*):allow:([^:]+)', line, re.I)
            if check_broad and broad:
                require(not any(flag in broad[1] for flag in 'rwpdDCo'),
                        'Broad DSM access detected. Review WIP ACLs before granting access.')
            if 'group:' + name + ':' in line:
                match = re.fullmatch(r'\s*\[(\d+)\]\s+group:' + re.escape(name) +
                                     r':(\S+)\s+\(level:0\)\s*', line)
                require(match, 'Unrecognized or inherited managed rule')
                entries.append((match[1], match[2]))
        return entries

    def rule(self, path, name, rights, remove, apply):
        # Pin the directory so a concurrent rename or symlink cannot redirect a privileged edit.
        fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            handle = '/proc/self/fd/' + str(fd)
            require(os.readlink(handle) == str(path), 'ACL path changed')
            self.edit(fd, handle, path, name, rights, remove, apply)
        finally:
            os.close(fd)

    def edit(self, fd, handle, path, name, rights, remove, apply):
        entries = self.rules(fd, name, not remove and rights.endswith(':fd--'))
        require(not entries or (len(entries) == 1 and entries[0][1] == rights),
                'Unexpected explicit ACL. Inspect this folder manually.')
        if bool(entries) != remove:
            return
        print('Apply' if apply else 'Preview', 'remove' if remove else 'add', name, rights, path)
        if not apply:
            return
        if remove:
            # Never clear a complete ACL or break inheritance.
            require(self.rules(fd, name) == entries, 'ACL changed concurrently')
            run('synoacltool', '-del', handle, entries[0][0], pass_fds=(fd,))
        else:
            run('synoacltool', '-add', handle, 'group:' + name + ':' + rights, pass_fds=(fd,))
        after = self.rules(fd, name)
        require((not after if remove else len(after) == 1 and after[0][1] == rights),
                'ACL change not confirmed')


def inspect_acl(output, private, services):
    """Conservative screening of explicit and inherited allows. Never modify a protected ACL."""
    seen = False
    unknown = False
    for line in output.splitlines():
        if not line.lstrip().startswith('['):
            continue
        rule = re.fullmatch(r'\s*\[\d+\]\s+([^:]+):([^:]*):(allow|deny):([a-zA-Z-]+):\S+\s+\(level:\d+\)\s*', line)
        if not rule:
            unknown = True
            continue
        seen = True
        kind, name, mode, rights = rule.groups()
        if mode == 'deny' or (kind == 'user' and name.casefold() in services | {'root', 'admin'}):
            continue
        if kind == 'group' and name.casefold() == 'administrators':
            continue
        if any(flag in rights for flag in ('rwxpdaARWDCo' if private else 'wpdDAWCo')):
            return 'risk'
    return 'clear' if seen and not unknown and 'ACL version:' in output else 'unknown'


def protected_checks(config, project, root):
    result = {}
    services = {value.casefold() for value in config['protected']}
    for relative in project.get('protected', []):
        try:
            parts = relative.split('/')
            require(relative == '_CDE_STORAGE' or (len(parts) == 2 and parts[0] in config['stages']
                    and parts[1] in ('02_SHARED', '03_PUBLISHED')), 'Unexpected protected path')
            path = checked_path(root, project['folder'] + '/' + relative)
            fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
            try:
                handle = '/proc/self/fd/' + str(fd)
                require(os.readlink(handle) == str(path), 'ACL path changed')
                output = run('synoacltool', '-get', handle, pass_fds=(fd,))
                result[relative] = inspect_acl(output, relative == '_CDE_STORAGE', services)
            finally:
                os.close(fd)
        except Exception:
            result[relative] = 'unknown'
    return result


def targets(root, relative):
    # Navigation on this folder only. No inheritance to sibling stages or disciplines.
    parts = relative.split('/')
    require(len(parts) in (4, 5) and parts[-2] == '01_WIP'
            and re.fullmatch(r'[A-Z][A-Z0-9_-]{0,23}', parts[-1]), 'Invalid WIP path')
    for i in range(len(parts)):
        yield checked_path(root, '/'.join(parts[:i])), 'allow:r-x---a-R-c--:----'
    # No ACL/owner changes. Delete children but do not grant deletion of the discipline root itself.
    yield checked_path(root, relative), 'allow:rwxp-DaARWc--:fd--'


def validate(config, plan):
    root = Path(config['root'])
    require(len(root.parts) >= 3 and re.fullmatch(r'volume[0-9]+', root.parts[1]),
            'Expected /volumeN/share[/company]')
    for part in root.parts[2:]:
        component(part)
    require(root.is_dir() and checked_path(root, '') == root, 'Invalid local root')
    require(plan['schema'] == 1 and plan['company'] == identifier(config['company'])
            and plan['root'] == '/' + '/'.join(root.parts[2:])
            and abs(time.time() - plan['issued']) < 180, 'Wrong company, share, schema or time')
    require(isinstance(plan['projects'], list), 'Missing projects')
    projects, groups, folders, parents, users = set(), set(), set(), set(), {}
    for project in plan['projects']:
        pid = identifier(project['id'])
        parts = project['folder'].split('/')
        require(len(parts) in (1, 2), 'Invalid project depth')
        folder = '/'.join(component(part) for part in parts).casefold()
        first = parts[0].casefold()
        require(pid not in projects and folder not in folders and folder not in parents and first not in folders
                and type(project['enabled']) is bool and re.fullmatch('[a-f0-9]{64}', project['version']),
                'Duplicate or invalid project')
        projects.add(pid)
        folders.add(folder)
        if len(parts) == 2:
            parents.add(first)
        for aid, username in project['accounts'].items():
            require(users.setdefault(identifier(aid), username) == username, 'Conflicting account')
        for name, group in project['groups'].items():
            path = group['path']
            expected = 'cde_' + hashlib.sha256((pid + '/' + path).encode()).hexdigest()[:11]
            require(name == expected and name not in groups and group['accounts']
                    and isinstance(group['accounts'], list)
                    and set(group['accounts']) <= set(project['accounts']), 'Invalid group')
            component(path.split('/')[0])
            require(len(path.split('/')) == 3 and path.split('/')[1] == '01_WIP'
                    and re.fullmatch(r'[A-Z][A-Z0-9_-]{0,23}', path.split('/')[2]), 'Invalid WIP path')
            groups.add(name)
    return root, users


def reconcile(config, plan, state, dsm, apply, save):
    root, users = validate(config, plan)
    require(state['scope'] == [plan['company'], str(root)], 'State file belongs to a different root')
    owned, pins = state['groups'], state['uids']
    checks, reports, wanted, previews = {}, {}, {}, {}
    protected = {value.casefold() for value in config['protected']} | {'admin', 'guest', 'root'}
    retired_errors = []
    for aid, username in users.items():
        try:
            status, uid = dsm.identity(username, protected)
            if status == 'verified':
                if pins.setdefault(aid, uid) != uid:
                    status = 'changed'
            checks[aid] = status
        except Exception as error:
            print('DSM account lookup failed', aid, type(error).__name__, file=sys.stderr)
            checks[aid] = 'error'
    save()
    for project in plan['projects']:
        pid = project['id']
        statuses = {aid: checks[aid] for aid in project['accounts']}
        active = project['enabled']
        mode = ('applied' if active else 'disabled') if apply else 'preview'
        if 'error' in statuses.values() or project.get('invalid'):
            mode = 'error'
        reports[pid] = dict(version=project['version'], accounts=statuses, mode=mode)
        if project.get('protected'):
            reports[pid]['protected'] = protected_checks(config, project, root)
        for name, group in project['groups'].items():
            if group['path'].split('/')[0] not in config['stages']:
                print('Unapproved stage directory', pid, name, file=sys.stderr)
                reports[pid]['mode'] = 'error'
                continue
            members = {users[aid] for aid in group['accounts'] if checks[aid] == 'verified'}
            if len(members) != len(group['accounts']) and active:
                reports[pid]['mode'] = 'error'
            if members and (active or not apply):
                wanted[name] = (pid, project['folder'] + '/' + group['path'], members)
            elif members:
                previews[name] = (pid, project['folder'] + '/' + group['path'], members)

    def fail(pid, name, error):
        print('Sync failure', pid, name, str(error), file=sys.stderr)
        if pid in reports:
            reports[pid]['mode'] = 'error'
        else:
            retired_errors.append(name)

    # Withdraw old membership first. Missing, disabled and replaced users never receive rights.
    failed = set()
    for name, record in owned.items():
        pid, path, gid = record['project'], record['path'], record['gid']
        try:
            require(re.fullmatch('cde_[a-f0-9]{11}', name), 'Invalid state group')
            current = dsm.group(name)
            if not current and record.get('retired') and name not in wanted and name not in previews:
                continue
            require(current and current[0] == gid, 'Missing or replaced managed group')
            target = wanted.get(name)
            require(not target or target[:2] == (pid, path), 'Managed target changed')
            keep = current[1] & target[2] if target else set()
            if current[1] != keep:
                print('Remove members' if apply else 'Would remove members', name, sorted(current[1] - keep))
                if apply:
                    dsm.members(name, gid, keep)
            if not target and not record.get('retired'):
                for folder, rights in reversed(list(targets(root, path))):
                    if folder.exists():
                        dsm.rule(folder, name, rights, True, apply)
                if apply:
                    record['retired'] = True
                    save()
        except Exception as error:
            failed.add(name)
            fail(pid, name, error)

    # Projects awaiting activation still receive a preflight when the scheduler runs with --apply.
    for name, (pid, path, members) in {**previews, **wanted}.items():
        if name in failed:
            continue
        change = apply and name in wanted
        try:
            current = dsm.group(name)
            if name not in owned:
                require(current is None, 'Group already exists outside CDE')
                print('Create group' if change else 'Would create group', name)
                if change:
                    gid = dsm.create(name)
                    owned[name] = dict(project=pid, path=path, gid=gid)
                    save()
            else:
                require((owned[name]['project'], owned[name]['path']) == (pid, path), 'Managed target changed')
                if change and owned[name].pop('retired', False):
                    save()
            for folder, rights in targets(root, path):
                dsm.rule(folder, name, rights, False, change)
            if not current or current[1] != members:
                print('Set members' if change else 'Would set members', name, sorted(members))
                if change:
                    dsm.members(name, owned[name]['gid'], members)
        except Exception as error:
            fail(pid, name, error)
    if retired_errors:
        # Keep the error visible even when the affected project no longer exists in Arhint.
        raise RuntimeError('Cannot withdraw retired groups: ' + ', '.join(retired_errors))
    return reports


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def exchange(config, token, body=None):
    url = config['portal'].rstrip('/') + '/cde/sync/exchange/' + identifier(config['company'])
    require(url.startswith('https://'), 'HTTPS portal URL required')
    request = urllib.request.Request(url, data=None if body is None else json.dumps(body).encode(),
                                     headers={'X-Cde-Token': token, 'Content-Type': 'application/json'})
    with urllib.request.build_opener(NoRedirect()).open(request, timeout=30) as response:
        return json.load(response)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('config', type=Path)
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument('--init', action='store_true')
    modes.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    import fcntl
    os.umask(0o077)
    directory = args.config.resolve().parent
    require(os.geteuid() == 0 and directory.stat().st_uid == 0
            and not directory.stat().st_mode & 0o077, 'Use a root-only directory (0700)')
    with (directory / 'sync.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        config = json.loads(args.config.read_text(encoding='utf-8'))
        state_file = directory / 'sync-state.json'
        if args.init:
            with state_file.open('x') as out:
                json.dump(dict(scope=[identifier(config['company']), config['root']], token=secrets.token_hex(32),
                               groups={}, uids={}), out)
        info = state_file.lstat()
        require(stat.S_ISREG(info.st_mode) and info.st_uid == 0 and not info.st_mode & 0o077, 'Unsafe state file')
        state = json.loads(state_file.read_text())
        token = state['token']
        if args.init:
            print('Arhint sync key hash:', hashlib.sha256(token.encode()).hexdigest())
            return 0

        def save():
            temporary = directory / 'sync-state.new'
            with temporary.open('w') as out:
                json.dump(state, out)
                out.flush()
                os.fsync(out.fileno())
            temporary.replace(state_file)

        for tool in ('synogroup', 'synowebapi', 'synoacltool'):
            require(any(os.access(base + tool, os.X_OK) for base in ('/usr/syno/bin/', '/usr/syno/sbin/')),
                    'Missing DSM utility: ' + tool)
        plan = exchange(config, token)
        reports = reconcile(config, plan, state, DSM(), args.apply, save)
        require(exchange(config, token, reports).get('accepted') is True, 'Report not accepted')
        print('Applied' if args.apply else 'Preview', len(reports), 'projects')
        return int(any(report['mode'] == 'error' for report in reports.values()))


if __name__ == '__main__':
    sys.exit(main())
