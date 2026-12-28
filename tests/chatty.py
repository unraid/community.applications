"""Makes the Python tests say what they are doing.

Test cases extend chatty.TestCase instead of unittest.TestCase. It works the same, and each assertion
also prints what it tests, as written in the test, where it is, and whether it passed. Scripts without
a test case use check().

This prints to stderr, where unittest prints too, so that the lines stay in order.
"""
import ast
import functools
import inspect
import linecache
from pathlib import Path
import re
import sys
import unittest

__unittest = True  # keeps this file out of unittest's tracebacks

LIMIT = 200
_trees = {}
_notes = set()
_last_line = {}
_expecting = 0  # inside assertRaises, where a failed assertion can be what the test wants


def say(text):
	print(text, file=sys.__stderr__, flush=True)


def show(value, limit=LIMIT):
	text = repr(value)
	return text if len(text) <= limit else text[:limit] + '… (shortened)'


def _site():
	"""The frame of the test that called an assertion."""
	frame = sys._getframe(1)
	while frame and frame.f_code.co_filename in (__file__, functools.__file__):
		frame = frame.f_back
	return frame.f_code.co_filename, frame.f_lineno


def _call(file, line, name):
	"""The arguments of the call at this place, as written in the test."""
	if file not in _trees:
		source = Path(file).read_text()
		_trees[file] = source, ast.parse(source)
	source, tree = _trees[file]
	calls = [node for node in ast.walk(tree) if isinstance(node, ast.Call) and node.lineno <= line <= node.end_lineno
			and getattr(node.func, 'attr', getattr(node.func, 'id', None)) == name]
	if not calls:
		return None
	node = max(calls, key=lambda call: call.lineno)
	return [re.sub(r'\s*\n\s*', ' ', ast.get_source_segment(source, part) or '') for part in node.args]


def _introduce(file, line):
	"""Print the comment that introduces the lines leading up to an assertion, once."""
	previous = _last_line.get(file, 0)
	_last_line[file] = line
	stop = max(previous if previous < line else 0, line - 15)
	for number in range(line - 1, stop, -1):
		if not linecache.getline(file, number).lstrip().startswith('#'):
			continue
		first = number
		while linecache.getline(file, first - 1).lstrip().startswith('#'):
			first -= 1
		if (file, number) not in _notes:
			_notes.add((file, number))
			say('\n  # ' + ' '.join(linecache.getline(file, at).strip().lstrip('# ') for at in range(first, number + 1)))
		return


WORDS = {
	'assertEqual': 'should equal', 'assertNotEqual': 'should not equal', 'assertIn': 'should be in', 'assertNotIn': 'should not be in',
	'assertGreater': 'should be greater than', 'assertGreaterEqual': 'should be at least', 'assertLess': 'should be less than',
	'assertLessEqual': 'should be at most', 'assertIs': 'should be', 'assertIsNot': 'should not be', 'assertRegex': 'should match',
	'assertNotRegex': 'should not match', 'assertTrue': 'should be true', 'assertFalse': 'should be false',
	'assertIsNone': 'should be None', 'assertIsNotNone': 'should not be None',
}


def _announce(name, args):
	file, line = _site()
	_introduce(file, line)
	code = _call(file, line, name) or []
	if len(code) < len(args):  # some were passed by name
		code = [show(arg) for arg in args]
	code = [part if len(part) <= 240 else part[:240] + '…' for part in code]
	if name.startswith('assertRaises'):
		condition = 'the next step should raise ' + ' saying '.join(code[:2])
	elif name in WORDS and len(code) > 1 and name not in ('assertTrue', 'assertFalse', 'assertIsNone', 'assertIsNotNone'):
		condition = f'{code[0]} {WORDS[name]} {code[1]}'
	elif name in WORDS:
		condition = f'{code[0]} {WORDS[name]}'
	else:
		condition = f'{name}({", ".join(code)})'
	say(f'  → Testing: {condition}  ({Path(file).name}:{line})')


def _passed(detail=''):
	TestCase.passed += 1
	say('    ✓ PASS' + (f' — {detail}' if detail else ''))


def _failed(detail):
	if _expecting:
		say('    · this failed, inside a check that expects an error')
		return
	TestCase.failed += 1
	say(f'    ✗ FAIL: {detail}')


def check(name, condition, detail=''):
	"""An assertion for a script without a test case."""
	file, line = _site()
	_introduce(file, line)
	code = _call(file, line, 'check') or []
	say(f'  → Testing: {name}')
	say(f'      check: {code[1] if len(code) > 1 else ""}  ({Path(file).name}:{line})')
	if condition:
		_passed()
	else:
		_failed(f'{name} — {show(detail, 4000)}' if detail else name)
		raise AssertionError(name, detail)


class _Raises:
	"""Reports how a `with self.assertRaises(...)` block ended."""

	def __init__(self, context):
		self.context = context

	def __enter__(self):
		global _expecting
		_expecting += 1
		return self.context.__enter__()

	def __exit__(self, kind, error, trace):
		global _expecting
		_expecting -= 1
		try:
			handled = self.context.__exit__(kind, error, trace)
		except AssertionError as problem:
			_failed(problem)
			raise
		if handled:
			_passed(f'it raised {show(error)}')
		else:
			_failed(f'it raised something else: {show(error)}')
		return handled


def _wrap(name):
	real = getattr(unittest.TestCase, name)
	signature = inspect.signature(real)

	@functools.wraps(real)
	def assertion(self, *args, **kwargs):
		# Assertions use each other. Only the one in the test is reported.
		if self._busy:
			return real(self, *args, **kwargs)
		# In the order of the parameters, also when the test passes them by name.
		values = signature.bind(self, *args, **{key: value for key, value in kwargs.items() if key != 'msg'}).args[1:]
		_announce(name, values)
		self._busy = True
		try:
			result = real(self, *args, **kwargs)
		except AssertionError as problem:
			_failed(problem)
			raise
		finally:
			self._busy = False
		if name.startswith('assertRaises') and result is not None:
			return _Raises(result)
		_passed('' if name.startswith('assertRaises') else f'got {show(values[0])}')
		return result
	return assertion


class TestCase(unittest.TestCase):
	passed = 0
	failed = 0
	_busy = False

	def run(self, result=None):
		name = self._testMethodName
		about = ' '.join((getattr(self, name).__doc__ or '').split())
		say(f'\n\n▶ Starting: {name[5:].replace("_", " ")}  ({type(self).__module__}.{type(self).__name__})' + (f'\n   {about}' if about else ''))
		before = TestCase.passed
		outcome = super().run(result)
		result = result or outcome
		bad = [case for case, _ in result.failures + result.errors if getattr(case, 'test_case', case) is self]
		skipped = [why for case, why in result.skipped if case is self]
		if bad:
			say(f'\n✗ FAILED: {name}')
		elif skipped:
			say(f'\n- SKIPPED: {name} — {skipped[0]}')
		else:
			say(f'\n✓ PASSED: {name} ({TestCase.passed - before} checks)')
		return outcome

	def subTest(self, msg=None, **params):
		say('\n  ▷ Case: ' + ', '.join(([str(msg)] if msg is not None else []) + [f'{key}={show(value)}' for key, value in params.items()]))
		return super().subTest(msg, **params) if msg is not None else super().subTest(**params)

	@classmethod
	def tearDownClass(cls):
		super().tearDownClass()
		say(f'\n━━ {cls.__module__}.{cls.__name__} finished. So far {TestCase.passed} Python checks passed, {TestCase.failed} failed')


for _name in dir(unittest.TestCase):
	if _name.startswith('assert') and _name[6:7].isupper() and _name not in ('assertLogs', 'assertNoLogs', 'assertWarns', 'assertWarnsRegex'):
		setattr(TestCase, _name, _wrap(_name))
