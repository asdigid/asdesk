import pathlib
import stat
import sys
import types
import unittest


SOURCE = (pathlib.Path(__file__).parents[2] / 'server-agent/repair_worker_imports.sh').read_text()
BLOCK = SOURCE.split("    block = '''", 1)[1].split("'''", 1)[0]


class Entry:
    def __init__(self, name, mode, uid=0):
        self.name, self.mode, self.uid = name, mode, uid
        self.suffix = pathlib.Path(name).suffix
        self.parents = ()

    def lstat(self):
        return types.SimpleNamespace(st_mode=self.mode, st_uid=self.uid)

    def is_dir(self):
        return stat.S_ISDIR(self.mode)

    def __str__(self):
        return self.name


class WorkerImportsTest(unittest.TestCase):
    def run_block(self, entries, root_mode=stat.S_IFDIR | 0o755):
        directory = Entry('/trusted/agent', root_mode)
        directory.iterdir = lambda: iter(entries)
        isolated_sys = types.SimpleNamespace(path=['/stdlib'])
        exec(compile(BLOCK, '<worker-import-repair>', 'exec'), {
            'Path': lambda _: directory, 'stat': stat, 'sys': isolated_sys,
        })
        return isolated_sys.path

    def test_root_owned_modules_become_importable_under_isolation(self):
        paths = self.run_block([Entry('client_management.py', stat.S_IFREG | 0o644)])
        self.assertEqual(['/trusted/agent', '/stdlib'], paths)

    def test_writable_module_is_rejected(self):
        with self.assertRaisesRegex(RuntimeError, 'Untrusted worker import'):
            self.run_block([Entry('client_management.py', stat.S_IFREG | 0o666)])

    def test_non_root_module_is_rejected(self):
        with self.assertRaisesRegex(RuntimeError, 'Untrusted worker import'):
            self.run_block([Entry('client_management.py', stat.S_IFREG | 0o644, uid=1000)])

    def test_symlink_module_is_rejected(self):
        with self.assertRaisesRegex(RuntimeError, 'Untrusted worker import'):
            self.run_block([Entry('client_management.py', stat.S_IFLNK | 0o777)])

    def test_writable_directory_is_rejected(self):
        with self.assertRaisesRegex(RuntimeError, 'Untrusted worker directory'):
            self.run_block([], stat.S_IFDIR | 0o777)


if __name__ == '__main__':
    unittest.main()
