<!-- Release notes. The release PR to master fills this in from merged PR titles: edit it there, not in other PRs. -->

- Fixed: Guard missing application metadata and logging version
- Fixed: Preserve entities and safely render angle brackets
- Fixed: Coordinate automatic completion dialog dismissal
- Fixed: Refresh installed Docker state after uninstall
- Changed: Render all-apps view from memory instead of re-reading displayed.json
- Fixed: Validate configured page sizes
- Changed: Compute searchArray upper bound once
- Fixed: Forward plugin dialog options on beta
- Fixed: Restore repository view on beta
- Added: Offer beta installation from the feed
- Fixed: Wait for refreshed feed before offering beta
- Fixed: Block ESC on open dialogs and hide the task tray on the Apps page
- Fixed: Stop PHP warnings when a spotlight has no translation
- Fixed: Stop debug() looping when the log folder is missing
- Fixed: Remove moderation and feed links, fix out-of-memory error
- Fixed: Make the whole Install, Support and Donate buttons clickable
- Fixed: Stop PHP warnings when debug logging runs without the CA paths
