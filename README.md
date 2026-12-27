# Community Applications: a visual walkthrough

This guide walks through Community Applications (CA) in Unraid's **Apps** tab. The screenshots were taken on a running test server on 12 December 2026, using Unraid OS 7.4.1 and CA 2026.12.12f. App names, counts, rankings, and resource readings change over time. The steps and screenshots show what was actually visible during this walkthrough.

## Start here

 Open **Apps** in the Unraid navigation bar. CA is a catalog for Docker containers and Unraid plugins. A Docker app normally opens Unraid's container template so you can configure it. A plugin installs through CA. A batch of saved Docker apps from **Previous Apps** also runs through CA; that distinction matters when you look for CA's **Install Logs**.

## 1. Find your way around

![CA home with discovery rows and left navigation](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/01-home.png)

The left side has three useful groups:

| Area | What it does |
| --- | --- |
| **Home** | Shows Recently Added, Spotlight, Trending, Top Installs, Popular Plugins, and Random rows. Use a row's **Show More** tile to open its full list. You can change the order of the rows in [Settings](#13-adjust-cas-own-settings). |
| **Installed Apps** | Shows what is installed now. Choose **All**, **Docker**, or **Plugins**. |
| **Previous Apps** | Shows apps whose saved templates can be installed again. Its **Docker** and **Plugins** filters are useful for batch selection. |
| **Pinned Apps** | Shows apps you pinned from a details panel. |
| **Favourite Repo** | Shows apps from repositories you marked as favourites. |
| **Action Centre** | Collects apps that need attention, including available updates. |
| **Categories** | Browse by purpose, such as Backup, Downloaders, Game Servers, Media Applications, Media Servers, Network Services, Plugins, Security, and Tools / Utilities. |
| **All Apps** and **Repositories** | Browse the whole catalog or repository profiles. |

The other visible categories are AI, Cloud, Crypto Currency, Drivers, Home Automation, Language, Other, and Productivity. The search box, sort control, **Install Logs**, **Info**, and **Settings** sit above the results. A card shows the app name, maintainer or repository, short description, actions, and badges such as **Installed**, **Stopped**, **Update Available**, **Deprecated**, **Docker Official**, or **Unraid Official**.

## 2. Search while you type

Click the CA search box and type a few letters. The cards update as the query changes; you do not have to submit a form. With `se` typed, CA showed matching cards and a horizontal row of suggested terms above them. Those suggestions are **buttons**: click one to use it as the query.

![Live CA results and autocomplete buttons for se](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/13-search-live.png)

Clicking the `searxng` suggestion replaced the query and narrowed the visible results to ten in this capture. **Clear Search** in the left navigation, or the **×** in the search box, returns to browsing. The **DockerHub** button beside the result controls is available for any search and runs the same query against Docker Hub.

![Search after choosing the searxng autocomplete button](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/14-search-chosen.png)

The exact result count can change with the feed. In this walkthrough, the search moved from 4,734 matches for `se` to ten for `searxng`. To match only on app name, author, and repository, turn on **Limit search results** in [Settings](#13-adjust-cas-own-settings).

## 3. Browse a category without page buttons

Choose **Media Servers → All**. The first visible group showed `1 - 12 of 493`. Scroll down repeatedly: CA brings later cards into the same scrolling view. The counter moved to `33 - 44 of 493` and then `101 - 112 of 493`. There is no **Next page** button to press. This is the virtual paging behavior: CA keeps a manageable set of cards on screen while the scroll position moves through the larger result set.

![Media Servers at the start of the result list](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/10-media-start.png)

![Media Servers after scrolling down](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/11-media-scroll.png)

![Media Servers farther down the same list](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/12-media-deeper.png)

The same card controls work wherever a card appears. The number at the top tells you which part of the filtered list is in view; it is not a separate page number.

## 4. Read a card before installing

The **Spotlight** row is a useful place to see the full app details. This walkthrough opened **SearXNG** from Spotlight. Its details panel shows the app type, description, spotlight note, links to the project, support, and image registry, the maintainer, download information, and other metadata. **Pin** saves the app to Pinned Apps; the repository/profile controls lead to more apps by that maintainer.

![SearXNG Spotlight details panel](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/03-spotlight-details.png)

Use **Details** when you want to check an app's description, requirements, repository, or install route. **Install** is the next action only after those details make sense for your server.

## 5. Open pictures and video in the media popup

Click the large app icon or media preview in a details panel to open CA's enlarged media popup. It dims and blurs the catalog behind the media. Use the thumbnail strip or left and right arrows to move between items. The counter shows your place; **Full size** enlarges the current image, and **×** or Escape closes the viewer.

![SearXNG icon enlarged in the CA media popup](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/15-image-popup.png)

**Muse360** is the picture-heavy example. From **Recently Added → Show More**, open its details and media viewer. Its gallery had nine items: the icon and eight screenshots. Clicking a thumbnail jumped straight to item `8 of 9`, shown below. The row of thumbnails makes it easy to inspect a particular screen without stepping through every picture.

![Muse360 media popup with nine thumbnails and image eight selected](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/21-muse360-gallery.png)

**User Scripts** shows how a mixed gallery works. Open its details from search or Installed Apps, then open the media viewer. Item `2 of 3` was a screenshot of its interface; the last thumbnail was a video. The popup keeps the same arrows and thumbnail strip when you move from a photo to video.

![User Scripts image in a mixed photo and video gallery](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/22-user-scripts-photo.png)

Selecting the video thumbnail opened an embedded player inside the same popup. The playback controls belong to the video player; the popup's close button remains at the top right. CA's **Autoplay videos** switch in [Settings](#13-adjust-cas-own-settings) controls automatic playback.

![User Scripts video playing in the media popup](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/20-user-scripts-video.png)

## 6. Install one Docker app from Spotlight

For the single-container example, click **Install** on Spotlight's **SearXNG**. CA passes the app's template to Unraid's **Add Container** form. Review the name, repository, network, ports, appdata path, and other fields there. In this capture, **Community Applications adjusted the suggested host port** from 8080 to 8082 because 8080 was already in use. This behavior is optional: control it with **Adjust Ports** in CA's [Settings](#13-adjust-cas-own-settings). **Apply** in Unraid would perform the install after you review the form.

![Unraid Add Container form opened from SearXNG Spotlight](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/04-spotlight-add-container.png)

The walkthrough stopped at this form; it did **not** apply the SearXNG template. This normal single-Docker path is an Unraid install handoff, so its log is added to CA's Install Logs when it finishes, if you are still on the page (Unraid 7.4 or newer). For an installed container, use its **Manage** action or Unraid's **Docker** tab to operate it.

## 7. Search Docker Hub from CA

Search CA for `blah`. CA showed **No Matching Applications Found**. The **DockerHub** button is still present beside the search box; it is available on searches even when CA does have matches. Click it to run the same search against Docker Hub.

![CA search for blah with no catalog matches and the DockerHub button](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/25-blah-no-results.png)

The Docker Hub results appeared as cards in CA. In this capture the first card was **kglueck/blah**. Click **Install** on that card to let CA build a container template from the image information. The card's separate **Docker Hub** link opens the third-party registry page.

![Docker Hub search results inside CA with kglueck/blah first](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/26-blah-dockerhub-results.png)

On **Add Container**, scroll all the way down to review what CA filled in. For `kglueck/blah`, CA automatically added the image's exposed **port 5000** and its declared variables. CA also fills in declared paths when an image exposes them; this particular image had **no Path entries** to add. Check the generated fields against the image's documentation before applying it. Opening this form did not install the container; **Apply** would do that.

![Bottom of the generated kglueck/blah Add Container form showing port 5000 and variables](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/27-blah-generated-template.png)

## 8. Install several saved Docker apps through CA

This part was carried out on the test server. Open **Previous Apps → Docker**, tick the checkboxes for the saved apps you want, then click the bottom **Install 2 Selected Applications** button. We selected **binhex-makemkv** and **Terraria**.

![Two Docker apps selected in Previous Apps](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/07-previous-selected.png)

CA then asks for confirmation. The prompt explains that it uses each app's most recently saved template **without asking you to edit its fields**. After **Yes, Install Them**, the **Install Applications** popup reported **In Progress** while the images were pulled and the containers were created. This is the actual installation, not a mockup.

![CA installing both selected Docker apps](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/08-multi-install-progress.png)

When the batch finished, both install commands reported success and the apps appeared in **Installed Apps**. That confirms the install commands completed; it does not by itself prove an app is healthy or configured the way you want. Check the app's status and settings before relying on it.

**Saved-template check:** this batch reused saved values, including empty VNC/game password fields and published host ports. Review those settings in Unraid before exposing either service beyond your trusted network. The log includes saved paths and ports. Review those values for your own server before repeating a batch install.

## 9. Read CA's Install Logs

Install Logs need Unraid 7.4 or newer. Older versions do not show the button.

After CA completed the batch, an **Install Logs** button appeared above the catalog. The same list opens from the Install Logs icon in Unraid's header on every page, which shows once there is a log. It lists what ran, newest first: the time, with how long it took when that is known, whether it finished or failed, the apps, and where it was started: Community Applications, Docker's **Add Container** or **Update Container** form, or the Unraid tab, such as **Plugins**. Failed ones are marked in red. Click a line to read its full output, and **Done** to go back to the list. **Done** on the list closes the dialog.

CA keeps each log for at least 24 hours and deletes older ones the next time it saves a log. A restart of the server also clears them. The screenshot below shows the output of one log in an earlier version, including Terraria's `docker run` command and **The command finished successfully!**

![CA Install Logs after the two-app batch finished](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/09-install-logs.png)

**What belongs in this log:** everything Unraid runs as a task, wherever you start it: installs and updates in CA, updates on the **Docker** and **Plugins** pages, and VM tasks. It also lists a single Docker app you install or edit through Unraid's **Add Container** or **Update Container** form, saved when its output ends. Leaving that page before then does not save its log. A task's log is saved while an Unraid page is open in a browser. If none is open when a task finishes, the next page you open saves it, unless the task was dismissed or finished more than 24 hours ago. **Info → Logs** is a different diagnostic view.

## 10. Check installed apps and resource use

Open **Installed Apps → All** to see plugins and containers together, or choose **Docker** or **Plugins**. The screenshot shows 35 installed catalog entries after the two-app batch; binhex-makemkv is visible in the second row. Cards offer **Details** and **Manage**. A badge can also say **Stopped**, **Update Available**, or **Deprecated**, so look at the card state before acting.

![Installed Apps after the batch install](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/16-installed-apps.png)

For live resource information, open **Installed Apps → Docker → LocalAI → Details**. The **Summary** tab uses four dial-style gauges for the container's CPU, Unraid host CPU, memory, and network traffic. These numbers are live readings; the screenshot's values are just one moment on the test server.

![LocalAI details with CPU, host CPU, memory, and network dials](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/23-localai-dials.png)

Choose **CPU** for a history graph comparing the container and host. **Memory** and **Network I/O** have their own tabs. The dials answer “what is happening now?” while the graph shows how the reading changed over time. If you do not see them, turn on **Display usage graphs** in [Settings](#13-adjust-cas-own-settings); it needs Unraid 7.2 or later.

![LocalAI CPU history graph](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/24-localai-cpu-history.jpg)

## 11. Handle updates in Action Centre

Open **Action Centre** to see items that need attention. In this capture it showed one deprecated plugin and two Docker apps with **Update Available** badges. Tick the update checkboxes and use **Update Selected Applications** when you are ready, or use **Select All** and **Clear** to manage the selection. The screenshot documents the controls; no update was run during this walkthrough.

![Action Centre with update checkboxes and batch actions](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/17-action-centre.png)

## 12. Pin apps and browse repositories

Use **Pin** in an app's details panel when you want a shortcut in **Pinned Apps**. In a repository profile, **Favourite** adds that repository to **Favourite Repo**. The **Repositories** view shows repository cards; **Details** opens a profile with its description, links, and catalog statistics. **See All Apps** then lists that repository's apps.

![Repository cards in CA](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/18-repositories.png)

![Repository profile with Favourite and See All Apps](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/19-repository-details.png)

## 13. Adjust CA's own settings

Click **Settings** above the catalog. These are CA display and behavior preferences, separate from the settings of any Docker container or plugin.

![Community Applications settings panel](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/05-settings.png)

**Save**, **Cancel**, and **Default** are at the top of the panel. This capture also shows **File Formats**, an internal option that most users do not see.

| Setting | What it does |
| --- | --- |
| **Allow install of second instance** | Offers a reinstall option on apps you already have, so you can add another copy using the template's default values. |
| **Allow CA to check for updates to applications** | Checks for app updates in the background. |
| **Limit search results** | Searches only the app name, author, and repository. |
| **Display usage graphs** | Shows the dials and graphs described in [section 10](#10-check-installed-apps-and-resource-use). Unraid 7.2 or later. |
| **Autoplay videos** | Plays videos automatically in the media popup, and as muted previews in the details panel. |
| **Use Cloudflare CDN** | Uses an alternative source for the application feed. |
| **Hide Deprecated Applications** | Hides deprecated apps from the catalog. They still show in Installed Apps and Previous Apps. |
| **Hide Incompatible Applications** | Hides apps marked as incompatible with your Unraid version. |
| **Disable Featured Applications** | Removes the featured row from Home. |
| **Home page order** | Changes the order of the rows on Home. See below. |
| **Adjust Ports** | Changes a suggested host port that is already in use when you install an app. |
| **Enable developer mode** | Unlocks developer features. Not recommended for general use. |
| **Delete all setting files** | Resets CA completely. This also removes your pinned apps and favourite repositories. |

### Save or cancel your changes

Nothing changes until you click **Save**, which saves everything in the panel and then reloads the page. **Save** is available only when you have changed something. **Cancel** closes the panel and discards your changes. Clicking outside the panel or pressing Escape does not close it.

**Default** puts the settings back to their defaults, and is available only when something differs from them. Click **Save** afterwards to keep the result.

### Change the order of the Home rows

1. On **Home page order**, click **Change**.
2. Drag the rows into the order you want. You can also select a row and move it with the up and down arrow keys.
3. To go back to CA's own order, click **Default**.
4. Click **OK** to keep the order shown, or **Cancel** to leave it as it was.
5. Click **Save** in the settings panel.

![Home page order popup with Random Apps moved up the list](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/28-home-page-order.png)

The new order applies to the rows on the Home page and to the menu under **Home**. The featured row is listed only when there are featured apps and **Disable Featured Applications** is off.

## 14. Find information and diagnostics

Use **Info** above the catalog for CA's version and supporting views, including **Statistics**, **Changes**, **Logs**, and **Help**. The Statistics screen shown here reports feed and catalog information. It is separate from a repository's own statistics and from the **Install Logs** of a CA-run installation.

![CA Statistics view from Info](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/06-statistics.png)

If an install fails, start with the log for the route that actually ran it: CA **Install Logs** for a CA batch or direct plugin install, and Unraid's container/install views for a single Docker template. The card's **Support** link is the next place to check app-specific requirements.

---

### About this capture

The screenshots show a test server on 12 December 2026. The two in the settings section were taken on 18 December 2026, using Unraid OS 7.4.2-rc.0.10. Names, paths, ports, and catalog data are examples. The only app installs performed for the walkthrough were the two saved Docker apps in the batch above; SearXNG and kglueck/blah were opened to their Unraid templates but not applied, and no plugin or update was installed.
