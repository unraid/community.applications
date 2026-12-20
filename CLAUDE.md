# Repo notes

## Pull requests

Run the challenge (`/limetech-challenge`) after every push to a pull request. This covers the push that opens a new PR and every later commit pushed to it. A result from an earlier commit does not carry over.

A pull request contains only the changes made for it. Do not mirror the live server's copy of the plugin into the branch unless the maintainer asks for it.

## JavaScript

Do not add keyboard event handlers (`keydown`, `keyup`, `keypress`) unless the maintainer explicitly asks for them. Bind new buttons and other clickable elements with `click` only, and leave off the `role='button' tabindex='0'` that goes with keyboard handling. Existing handlers that bind `click keydown` are not a pattern to copy. Do not remove them unasked either.
