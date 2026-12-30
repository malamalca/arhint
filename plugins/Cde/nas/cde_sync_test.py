"""Run with python3 -m unittest discover -s plugins/Cde/nas -p '*_test.py'. No real NAS calls."""
import contextlib
import hashlib
import io
import json
from pathlib import PurePosixPath
import sys
import time
from types import SimpleNamespace
import unittest
from unittest.mock import patch
import uuid

import cde_sync as sync


class Folder(PurePosixPath):
    def is_dir(self):
        return True

    def exists(self):
        return True


class FakeDSM:
    def __init__(self):
        self.accounts = {'alex': ('verified', 1050), 'sam': ('verified', 1051)}
        self.groups = {}
        self.acls = {}
        self.changes = []
        self.failure = False

    def identity(self, name, protected):
        return self.accounts[name]

    def group(self, name):
        return self.groups.get(name)

    def create(self, name):
        self.changes.append(('create', name))
        self.groups[name] = (7219, set())
        return 7219

    def members(self, name, gid, users):
        self.changes.append(('members', name, users))
        self.groups[name] = (gid, users)

    def rule(self, folder, group, rights, remove, apply):
        if self.failure:
            raise ValueError('ACL not supported')
        if not apply:
            return
        key = (str(folder), group)
        if remove:
            self.acls.pop(key, None)
        elif self.acls.get(key) != rights:
            self.acls[key] = rights
        else:
            return
        self.changes.append(('acl', key))


class AgentTests(unittest.TestCase):
    def test_protected_folder_screen(self):
        acl = 'ACL version: 1\n[0] user:cde-service:allow:rwxpDdaARWcCo:fd-- (level:0)\n'
        readers = '[1] group:architects:allow:r-x---a-R-c--:fd-- (level:1)'
        self.assertEqual('clear', sync.inspect_acl(acl, True, {'cde-service'}))
        self.assertEqual('clear', sync.inspect_acl(acl + readers, False, {'cde-service'}))
        self.assertEqual('risk', sync.inspect_acl(acl + readers, True, {'cde-service'}))
        self.assertEqual('risk', sync.inspect_acl(acl + readers.replace('r-x', 'rwx'), False, {'cde-service'}))
        self.assertEqual('unknown', sync.inspect_acl('ACL version: 1\n[0] other', True, set()))

    def setUp(self):
        self.dsm = FakeDSM()
        self.company, self.pid, self.a, self.b = (str(uuid.uuid4()) for _ in range(4))
        self.config = dict(company=self.company, root='/volume1/CDE/Example',
                           protected=['service'], stages=['03_PZI'])
        self.state = dict(scope=[self.company, self.config['root']], groups={}, uids={})
        self.path = '03_PZI/01_WIP/STR'
        self.name = self.group_name(self.path)
        self.project = dict(id=self.pid, enabled=True, folder='MyProject', version='d' * 64,
                            accounts={self.a: 'alex', self.b: 'sam'},
                            groups={self.name: dict(path=self.path, accounts=[self.a, self.b])})
        self.plan = dict(schema=1, company=self.company, root='/CDE/Example',
                         issued=time.time(), projects=[self.project])

    def group_name(self, path):
        return 'cde_' + hashlib.sha256((self.pid + '/' + path).encode()).hexdigest()[:11]

    def sync(self, apply=True):
        with patch.object(sync, 'Path', Folder), patch.object(sync.os.path, 'realpath', str), \
                contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            return sync.reconcile(self.config, self.plan, self.state, self.dsm, apply, lambda: None)

    def test_preview_apply_repeat_and_retire(self):
        self.assertEqual('preview', self.sync(False)[self.pid]['mode'])
        self.assertFalse(self.dsm.changes)
        self.assertEqual('applied', self.sync()[self.pid]['mode'])
        self.assertEqual({'alex', 'sam'}, self.dsm.groups[self.name][1])
        self.assertEqual(5, len(self.dsm.acls))
        for (path, group), rights in self.dsm.acls.items():
            self.assertEqual(self.name, group)
            self.assertEqual(path.endswith('/STR'), rights.endswith('fd--'))
            self.assertNotIn('Co', rights)
        self.assertEqual('members', self.dsm.changes[-1][0])
        self.dsm.changes.clear()
        self.sync()
        self.assertFalse(self.dsm.changes)
        self.project['groups'][self.name]['accounts'] = [self.a]
        self.sync()
        self.assertEqual({'alex'}, self.dsm.groups[self.name][1])
        self.dsm.changes.clear()
        self.plan['projects'] = []
        self.sync()
        self.assertEqual('members', self.dsm.changes[0][0])
        self.assertEqual(set(), self.dsm.groups[self.name][1])
        self.assertFalse(self.dsm.acls)

    def test_year_folder_navigation_and_retirement(self):
        self.project['folder'] = '_p2026/MyProject'
        self.assertEqual('applied', self.sync()[self.pid]['mode'])
        base = self.config['root'] + '/_p2026'
        self.assertEqual('allow:r-x---a-R-c--:----', self.dsm.acls[base, self.name])
        self.assertEqual('allow:rwxp-DaARWc--:fd--', self.dsm.acls[base + '/MyProject/' + self.path, self.name])
        self.plan['projects'] = []
        self.sync()
        self.assertFalse(self.dsm.acls)

    def test_reject_invalid_or_overlapping_project_folders(self):
        for folder in ('../Project', '2026/..', '2026/Project/Child', '/Project', '2026/'):
            self.project['folder'] = folder
            with self.assertRaises(ValueError):
                self.sync()
        self.project['folder'] = '2026/MyProject'
        self.plan['projects'].append(dict(self.project, id=str(uuid.uuid4()), folder='2026', groups={}))
        with self.assertRaises(ValueError):
            self.sync()
        self.assertFalse(self.dsm.changes)

    def test_project_switch_and_failed_preflight(self):
        self.project['enabled'] = False
        self.assertEqual('disabled', self.sync()[self.pid]['mode'])
        self.assertFalse(self.dsm.changes)
        self.dsm.failure = True
        self.assertEqual('error', self.sync()[self.pid]['mode'])
        self.assertFalse(self.dsm.changes)
        self.project['enabled'] = True
        self.assertEqual('error', self.sync()[self.pid]['mode'])
        self.assertFalse(self.dsm.groups[self.name][1])
        self.dsm.failure = False
        self.sync()
        self.assertTrue(self.dsm.groups[self.name][1])
        self.project['enabled'] = False
        self.sync()
        self.assertFalse(self.dsm.groups[self.name][1])
        self.assertFalse(self.dsm.acls)

    def test_disabled_and_recreated_users(self):
        self.sync()
        self.dsm.accounts['alex'] = ('blocked', None)
        self.dsm.accounts['sam'] = ('verified', 2000)
        report = self.sync()[self.pid]
        self.assertEqual({self.a: 'blocked', self.b: 'changed'}, report['accounts'])
        self.assertEqual('error', report['mode'])
        self.assertFalse(self.dsm.groups[self.name][1])
        self.assertFalse(self.dsm.acls)

    def test_refuse_unowned_and_replaced_groups(self):
        self.dsm.groups[self.name] = (8888, {'stranger'})
        self.assertEqual('error', self.sync()[self.pid]['mode'])
        self.assertFalse(self.dsm.changes)
        self.dsm.groups.clear()
        self.sync()
        self.dsm.changes.clear()
        self.dsm.groups[self.name] = (7777, {'stranger'})
        self.assertEqual('error', self.sync()[self.pid]['mode'])
        self.assertFalse(self.dsm.changes)

    def test_disallowed_stage_does_not_prevent_other_revocations(self):
        self.sync()
        path = '04_NEW/01_WIP/STR'
        self.project['groups'] = {self.group_name(path): dict(path=path, accounts=[self.a])}
        self.assertEqual('error', self.sync()[self.pid]['mode'])
        self.assertFalse(self.dsm.groups[self.name][1])
        self.assertNotIn(self.group_name(path), self.dsm.groups)

    def test_missing_retired_group_does_not_block_removals(self):
        self.sync()
        self.plan['projects'] = []
        self.sync()
        del self.dsm.groups[self.name]
        self.assertEqual({}, self.sync())

    def test_bad_scope_or_path_has_no_side_effects(self):
        for path in ('03_PZI/01_WIP/..', '03_PZI/02_SHARED/STR', '../01_WIP/STR', '03_PZI/01_WIP/STR/x'):
            self.project['groups'] = {self.group_name(path): dict(path=path, accounts=[self.a])}
            with self.assertRaises(ValueError):
                self.sync()
        self.plan['root'] = '/Other'
        with self.assertRaises(ValueError):
            self.sync()
        self.assertFalse(self.dsm.changes)

    def test_dsm_directory_and_expiry(self):
        user = SimpleNamespace(pw_name='alex', pw_uid=1050, pw_gid=100)
        modules = {'pwd': SimpleNamespace(getpwnam=lambda _: user),
                   'grp': SimpleNamespace(getgrnam=lambda _: SimpleNamespace(gr_gid=101))}
        with patch.dict(sys.modules, modules), patch.object(sync.os, 'getgrouplist', return_value=[100],
                                                           create=True), patch.object(sync, 'run') as command:
            for expiry, status in [('normal', 'verified'), ('now', 'blocked'), ('2020/1/1', 'blocked')]:
                command.return_value = 'Exec WebAPI\n' + json.dumps(dict(
                    success=True, data=dict(users=[dict(name='alex', uid=1050, expired=expiry)])))
                self.assertEqual(status, sync.DSM().identity('alex', set())[0])
            self.assertEqual('blocked', sync.DSM().identity('alex', {'alex'})[0])

    def test_only_exact_explicit_rule_can_be_removed(self):
        dsm = sync.DSM()
        rights = 'allow:r-x---a-R-c--:----'
        base = 'ACL version: 1\n[0] group:admins:allow:rwxpdDaARWcCo:fd-- (level:0)\n'
        rule = '[3] group:' + self.name + ':' + rights
        with patch.object(sync, 'run') as command:
            command.return_value = base + rule + ' (level:1)'
            with self.assertRaises(ValueError):
                dsm.edit(8, 'fd', 'folder', self.name, rights, True, True)
            self.assertEqual(1, command.call_count)
            acl = base + rule + ' (level:0)'
            command.side_effect = [acl, acl, '', base]
            with contextlib.redirect_stdout(io.StringIO()):
                dsm.edit(8, 'fd', 'folder', self.name, rights, True, True)
            self.assertEqual(('synoacltool', '-del', 'fd', '3'), command.call_args_list[-2][0])

    def test_broad_acl_and_failed_group_update_are_not_accepted(self):
        dsm = sync.DSM()
        with patch.object(sync, 'run') as command:
            command.return_value = 'ACL version: 1\n[0] group:users:allow:rwxpdDaARWc--:fd-- (level:1)'
            with self.assertRaises(ValueError):
                dsm.edit(8, 'fd', 'folder', self.name, 'allow:rwxp-DaARWc--:fd--', False, True)
            self.assertEqual(1, command.call_count)
            with patch.object(dsm, 'group', return_value=(99, {'old'})):
                with self.assertRaises(ValueError):
                    dsm.members(self.name, 99, set())
                self.assertEqual(('synogroup', '--member', self.name), command.call_args[0])
