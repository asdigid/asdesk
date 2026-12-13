import ast
from pathlib import Path
import unittest


SOURCE = Path(__file__).resolve().parents[2] / 'server-agent' / 'agent.py'


def shared_helper():
    source = SOURCE.read_text()
    node = next(node for node in ast.parse(source).body if isinstance(node, ast.FunctionDef) and node.name == 'sql_text')
    namespace = {}
    exec(compile(ast.get_source_segment(source, node), str(SOURCE), 'exec'), namespace)
    return namespace['sql_text']


class SqlTextCollationTest(unittest.TestCase):
    def test_domain_literal_has_explicit_unicode_collation(self):
        quote = shared_helper()
        self.assertEqual("(CONVERT(X'6b65726a612e73697465' USING utf8mb4) COLLATE utf8mb4_unicode_ci)", quote('kerja.site'))

    def test_empty_literal_is_valid_utf8mb4_with_the_same_collation(self):
        self.assertEqual("(CONVERT(X'' USING utf8mb4) COLLATE utf8mb4_unicode_ci)", shared_helper()(''))

    def test_untrusted_text_is_encoded_instead_of_interpolated_into_sql(self):
        value = "x'); DROP TABLE users; --\\\n"
        literal = shared_helper()(value)
        self.assertNotIn('DROP TABLE', literal)
        self.assertNotIn('\\', literal)
        encoded = literal.split("X'", 1)[1].split("'", 1)[0]
        self.assertEqual(value, bytes.fromhex(encoded).decode('utf-8'))

    def test_unicode_characters_survive_literal_encoding(self):
        literal = shared_helper()('école.日本.example')
        encoded = literal.split("X'", 1)[1].split("'", 1)[0]
        self.assertEqual('école.日本.example', bytes.fromhex(encoded).decode('utf-8'))

    def test_non_string_values_preserve_existing_text_conversion(self):
        self.assertEqual("(CONVERT(X'3237' USING utf8mb4) COLLATE utf8mb4_unicode_ci)", shared_helper()(27))


if __name__ == '__main__':
    unittest.main()
