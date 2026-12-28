# Repo notes

## Tests

Run every test with `./scripts/run-tests.sh` after finishing a code change and again before every push. Do this without being asked, and never ask the maintainer to run tests.

Tests say what they do. Each check prints what it tests, the condition, and PASS or FAIL. This comes from `tests/chatty.cjs` (take `assert` and `test` from there, not from node), `tests/lib.php` or `tests/chatty.php`, and `tests/chatty.py` (extend `chatty.TestCase`). Use these in new tests, and give each check a name that says what it tests.

Every test must pass before pushing. Fix the cause of a failure. Do not skip, weaken or delete a test to get a pass. If a test could not run, for example because the Unraid server is unreachable, report it as not run and do not call the suite passed.

The script includes a memory test that needs an Unraid server, set through `UNRAID_HOST` or `.unraid-host`. GitHub runs every test on every pull request (`.github/workflows/tests.yml`). It runs the memory test in a container that stands in for Unraid (`scripts/run-memory-test-container.sh`), so still run it on the real server before pushing. New test files go in `tests/` and are named `test_*.php`, `test_*.cjs`, `test_*.js` or `test_*.py` so that both the script and GitHub pick them up.

## Pull requests

Run the challenge (`/limetech-challenge`) after every push to a pull request. This covers the push that opens a new PR and every later commit pushed to it. A result from an earlier commit does not carry over.

After pushing a fix for a CodeRabbit comment, reply in its thread with the commit that fixed it, and resolve the thread. Do this without being asked. If you decline a comment, reply with the reason and resolve that thread too. Every CodeRabbit thread must end up resolved, with either a fix or a reason in it. Some findings are only in the review summary and have no thread. Answer those in a pull request comment.

A pull request contains only the changes made for it. Do not mirror the live server's copy of the plugin into the branch unless the maintainer asks for it.

## JavaScript

Do not add keyboard event handlers (`keydown`, `keyup`, `keypress`) unless the maintainer explicitly asks for them. Bind new buttons and other clickable elements with `click` only, and leave off the `role='button' tabindex='0'` that goes with keyboard handling. Existing handlers that bind `click keydown` are not a pattern to copy. Do not remove them unasked either.
