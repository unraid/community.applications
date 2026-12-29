# Contributing to Community Applications

Thanks for helping. Please read this before you open a pull request (PR).

## The short version

- Open your PR against `beta`. If it is for CA Next, the public beta version of CA, open it against `next`. Never open one against `master`.
- Do not change `plugins/CHANGES.md`, any `.plg` file, any `.txz` file or `ca.md5`. The release process and the maintainers handle those.
- Make sure your change works on Unraid 6.12 and every later version.
- Add tests for what you change.
- Resolve every CodeRabbit comment, with a fix or a reason.
- Write the PR title for users, because it becomes the release note when the plugin changes.

## Pick the right branch

| Your PR is for | Base branch |
| --- | --- |
| Community Applications (CA), the normal version | `beta` |
| CA Next, also called the public beta version of CA | `next` |

The names are easy to mix up: the public beta version is built from the `next` branch, not from the `beta` branch.

If a bug is in both versions, open the PR against `beta`, and say in the description that CA Next has it too. Fixes in `beta` do not reach `next` by themselves. If you are not sure, open an issue and ask.

GitHub selects `master` by default, so check two things:

1. Create your branch from the branch your PR goes into. A branch made from another one brings that branch's changes with it, and checks can fail because of them.
2. Choose that same branch as the base when you open the PR.

This example is for `beta`. For CA Next, use `next` in place of `beta`.

```bash
git clone https://github.com/YOUR-NAME/community.applications.git
cd community.applications
git remote add upstream https://github.com/unraid/community.applications.git
git fetch upstream
git switch --no-track -c fix/my-change upstream/beta
```

If you already started from `master`, move your commits to the right branch. Skip the first line if you already have the `upstream` remote.

```bash
git remote add upstream https://github.com/unraid/community.applications.git
git fetch upstream
git rebase --onto upstream/beta upstream/master
git push --force-with-lease -u origin HEAD
```

If Git suggests `git pull` after the rebase, do not run it. It brings the release files back.

`master` only takes releases from `beta`.

## Leave the generated files alone

Do not edit, rebuild or commit these files. The release process and the maintainers take care of them, and a PR that changes an installer, a package or `ca.md5` can fail its checks.

| File | What it is |
| --- | --- |
| `plugins/CHANGES.md` | The release notes, filled in from PR titles |
| `plugins/*.plg` | The installers. The main one holds the version, MD5 and change log |
| `archive/*.txz` | The built packages |
| `source/community.applications/usr/local/emhttp/plugins/community.applications/ca.md5` | The checksums of the plugin's files |

If a tool or a reviewer says that one of these is out of date, leave it. If your change needs different code in an installer, open an issue first.

## Make the change

- Keep each PR to one fix or feature. Leave out unrelated cleanup.
- For a large change, open an issue first so we can agree on the approach.
- The plugin's code is in `source/community.applications/usr/local/emhttp/plugins/community.applications/`.
- Indent with tabs, and leave no spaces at the ends of lines.
- Use jQuery in the plugin's JavaScript, like the code around it.
- Do not add keyboard event handlers unless a maintainer asks for them.
- Keep comments in `.page` files short and plain. Unraid runs these files through Markdown, so characters such as backticks, asterisks and square brackets in a comment can break the page.

## Keep it compatible

- Every change must work with CA on Unraid 6.12 and every later version. Unraid 6.12 has PHP 8.2, so do not use newer PHP features. The `lint` check finds newer syntax, but no check finds newer functions.
- Anything people can see must work in all four themes, on every version from 6.12: Black, White, Azure and Gray.
- On Unraid 7.2 and newer it must also be responsive. Check it on a phone-sized screen and in a narrow window, as well as at full width.

The exception is a feature that only exists on some Unraid versions. A change to it only has to work on those versions. Say in the PR which ones they are, and make sure CA still works as before on the others.

If you could not test one of these, say so in the PR.

## Add tests

A fix needs a test that fails without the fix and passes with it. A feature needs tests for what it adds. If something cannot be tested automatically, explain why in the PR and say how you checked it.

Put new tests in the `tests/` folder. Name them `test_*.php` or `test_*.cjs`, and put test data in `tests/fixtures/`.

Run one test like this:

```bash
php -d short_open_tag=1 tests/test_youtube_thumbnail.php
node tests/test_open_done.cjs
```

Run all the tests before you push. GitHub runs them again on your PR. If this is your first PR here, a maintainer has to approve that run before it starts.

**On `beta`**, PHP tests can use the helpers in `tests/lib.php`. Run all the tests like this:

```bash
for test in tests/test_*.php; do php -d short_open_tag=1 "$test" || echo "FAILED: $test"; done
for test in tests/test_*.cjs; do node "$test" || echo "FAILED: $test"; done
```

These three tests normally fail on your own computer, even when nothing is wrong:

- `test_description_entities.php` and `test_page_markdown.php` need Unraid's Markdown files. GitHub runs them with those files.
- `test_plugin_identity.php` checks a file that is not in `beta`. GitHub skips it.

**On `next`**, tests must use the shared helpers, or the test script reports them as failed. PHP tests use `tests/lib.php` or `tests/chatty.php`. JavaScript tests take `assert` and `test` from `tests/chatty.cjs`. One script runs everything:

```bash
./scripts/run-tests.sh
```

Its memory test needs an Unraid server, and runs your code there as root. Set `UNRAID_HOST=root@your-test-server` to use one. Without a server that test is reported as failed, and you can leave it to GitHub.

If any other test fails, fix the cause. Never skip, weaken or delete a test to get a pass.

Try the change on an Unraid test server as well. After the PR's preview build finishes, which also waits for approval on a first PR, a bot adds a comment with an install link for it.

## Open the PR

Start the title with a type, then say what changes for the user:

- `fix: show the moderator comment for deprecated apps`
- `feat: add a button that clears the cache`

Other types are `docs`, `test`, `refactor`, `perf`, `style`, `ci`, `build`, `chore` and `revert`. Describe what people will see, not the code you changed.

The `pr-title` check fails when the type is missing or not in lowercase, when only one word follows it, or when the title is cut off. It runs on PRs into every branch. Edit the title to run it again; you do not need to push.

In the description, include:

- what was wrong or missing, and what the PR does about it
- how you tested it, with the result
- the Unraid versions you tested on, and the themes and screen sizes if the change is visible
- screenshots, if the change is visible
- the issue it closes, if there is one, such as `Fixes #123`

## Get it ready to merge

**CodeRabbit.** CodeRabbit reviews PRs into `beta` and `next`, and its check has to pass. It does not review drafts, so mark your PR as ready for review. Deal with every comment, including the small ones:

- If you agree, push a fix, reply with the commit, and resolve the conversation.
- If you disagree, reply with the reason, and resolve the conversation.
- Some comments are only in the review summary. Answer those in a PR comment.

GitHub blocks the merge while a conversation is open. Resolve comments from people the same way.

**Checks.** Fix the cause of a failed check. The `lint` check looks for syntax errors in PHP, JavaScript, Python and Bash files. It runs on PRs into every branch, and has to pass on PRs into `beta`, `next` and `master`. PRs into `next` also have to be up to date, so update your branch from `next` when GitHub says it is out of date.

The `protected-files` check also fails when a PR changes one of these:

- anything in `.github/` or `scripts/`
- an existing test
- `.coderabbit.yaml` or `renovate.json`

New tests and fixtures are fine. If your PR has to change one of those files, explain why in the description. An admin then decides whether to merge it.

A maintainer merges the PR. A change in `beta` goes out with the next release of the normal version. A change in `next` goes into CA Next first, and into the normal version after `next` moves to `beta`.
