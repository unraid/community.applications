# Community Applications: a visual walkthrough

This guide walks through Community Applications (CA) in Unraid's **Apps** tab. The screenshots were taken on running test servers in December 2026 and January 2027, using Unraid OS 7.4 and CA 2026.12.12f or newer. App names, counts, rankings, and resource readings change over time. The steps and screenshots show what was actually visible during this walkthrough.

## Start here

Open **Apps** in the Unraid navigation bar. CA is a catalog for Docker containers and Unraid plugins. A Docker app normally opens Unraid's container template so you can configure it. A plugin installs through CA. Saved Docker apps from **Previous Apps** can also be installed by CA itself, one at a time or in a batch.

### What's new

| New | Where to read about it |
| --- | --- |
| Searches look at names, authors, and repositories first, with a **More Results** button for everything else | [Section 2](#2-search-while-you-type) |
| Official, favourite, and pinned apps come first in searches and categories | [Section 2](#which-apps-come-first) |
| As many favourite repositories as you like | [Section 12](#add-favourite-repositories) |
| CA finds Docker networks an app needs that do not exist, and offers to create them | [Section 6](#6-install-one-docker-app-from-spotlight) for one app, [section 8](#8-install-several-saved-docker-apps-through-ca) for a batch |
| **Install Logs** on every Unraid page, for every task and container | [Section 9](#9-read-cas-install-logs) |
| CA checks that apps really installed, and names any that did not | [Section 8](#8-install-several-saved-docker-apps-through-ca) |
| **Reinstall**, **Edit** and **Default Install** for apps you had before | [Section 8](#8-install-several-saved-docker-apps-through-ca) |
| READMEs and release notes from GitHub in the details panel | [Section 4](#4-read-a-card-before-installing) |
| Docker images that no container uses, listed in **Action Centre** so you can remove them | [Section 11](#remove-orphaned-images) |
| **Running** and **Stopped** badges on containers | [Section 10](#10-check-installed-apps-and-resource-use) |
| Your own order for the Home rows | [Section 13](#13-adjust-cas-own-settings) |
| **Clear Cache**, and recovery when CA runs out of memory | [Section 14](#14-find-information-and-diagnostics) |
| A new layout for phones and narrow windows | [Section 15](#15-use-ca-on-a-phone-or-in-a-narrow-window) |

### How much faster it is

This version (the beta) is about twice as fast to open as the normal version of CA. The Home page is ready sooner, whether or not CA has to download the app feed first.

| Time until Home is ready | Normal version | This version | Difference |
| --- | --- | --- | --- |
| Feed already downloaded | 1,210 ms | 677 ms | 533 ms less |
| Feed has to download | 2,216 ms | 1,289 ms | 927 ms less |

Each time is the average of three loads on the same server in December 2026. The server has an Intel Core i9-10900, 64 GB of memory, and a 2.5 Gbps network link to a 3 Gbps internet connection, and runs Unraid OS 7.4.2-rc.1.2. The clock starts when the server begins to build the **Apps** page. It stops when Home is on screen and you can browse. Your own times depend on your internet connection, most of all when the feed has to download.

## 1. Find your way around

![CA home with discovery rows and left navigation](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/29-home.jpg)

The left side has these entries:

| Area | What it does |
| --- | --- |
| **Home** | Shows Recently Added, Spotlight, Trending, Top Installs, Popular Plugins, and Random rows. Use a row's **Show More** tile to open its full list. You can change the order of the rows in [Settings](#13-adjust-cas-own-settings). |
| **Installed Apps** | Shows what is installed now. Choose **All**, **Docker**, or **Plugins**. |
| **Previous Apps** | Shows apps whose saved templates can be installed again. Its **Docker** and **Plugins** filters are useful for batch selection. |
| **Pinned Apps** | Shows apps you pinned from a details panel. |
| **Favourite Repo** | Shows the apps of all your [favourite repositories](#add-favourite-repositories). |
| **Action Centre** | Collects apps that need attention, including available updates, and [Docker images that no container uses](#remove-orphaned-images). It shows only when there is something in it. |
| **Categories** | Browse by purpose, such as Backup, Downloaders, Game Servers, Media Applications, Media Servers, Network Services, Plugins, Security, and Tools / Utilities. |
| **All Apps** and **Repositories** | Browse the whole catalog or repository profiles. |

The other visible categories are AI, Cloud, Crypto Currency, Drivers, Home Automation, Language, Other, and Productivity. The search box is above the results. The icons at the right end of that row are **Install Logs**, **Info**, and **Settings**. Install Logs shows only once there is a log. The sort control appears when you open a list or search. A card shows the app name, maintainer or repository, short description, actions, and badges such as **Running**, **Stopped**, **Installed**, **Update Available**, **Deprecated**, **Docker Official**, **Unraid Official**, **Favourite**, or **Pinned**.

## 2. Search while you type

Click the CA search box and type a few letters. The cards update as the query changes; you do not have to submit a form. A horizontal row of suggested terms shows above the cards. Those suggestions are **buttons**: click one to use it as the query. If the next letter you type matches nothing, the last suggestions stay on screen, so one typing mistake does not lose them.

Spaces do not matter, so `userscripts` finds **User Scripts**. A hyphen counts as a space, so `plex-media-server` and `plex media server` find the same apps.

**Clear Search** in the left navigation, the **×** in the search box, or Escape while you are typing in it clears the search and brings back what you were looking at before. The **DockerHub** button beside the result controls runs the same query against [Docker Hub](#7-search-docker-hub-from-ca).

### Limited results and More Results

A search first looks only at app names, authors, and repositories. This keeps the list short and is how every search starts; there is no setting for it. In this capture, `invoices` found 2 apps.

![Search for invoices with 2 results and the More Results button](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/55-search-limited.jpg)

Click **More Results** at the bottom of the screen to also search descriptions, categories, and other details. The same search then found 21 apps, because many apps mention invoices only in their description. Most of the extra apps come after the ones you already had. **Limit Results** goes back to the short list.

![The same search after More Results, with 21 results and the Limit Results button](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/56-search-more.jpg)

- **More Results** shows only when it would find more apps.
- If no name, author, or repository matches, CA searches everything by itself.
- During a search, **All Apps** in the left navigation is called **All Results**. It means the results from all categories, not the wider search.

### Which apps come first

Among the apps whose name or repository matches, these are always at the top of a search, together in one group:

- **Official** apps, with a **Docker Official** or **Unraid Official** badge
- apps from your [favourite repositories](#add-favourite-repositories), with a **Favourite** badge
- apps you [pinned](#12-pin-apps-and-choose-favourite-repositories), with a **Pinned** badge

![Search for home with official, favourite and pinned apps in the first two rows](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/57-search-order.jpg)

In this search for `home`, the first six cards are official, favourite, or pinned. **homeassistant** is both a favourite and pinned. The other apps start in the third row.

After that group come apps with exactly the name you typed, then other names and repositories that match, and then weaker matches, such as an app where only the author or the description matches. An official, favourite, or pinned app that is only a weaker match stays with the weaker matches, like **invoice-collector** in the search for `invoices` above.

Changing the sort order sorts each group by itself, so the first group stays at the top. An app you pin or favourite gets its badge straight away, and moves to the top the next time you search, sort, or open a category. Categories also show official, favourite, and pinned apps first. **All Apps** and the **Show More** lists from Home do not.

## 3. Browse a category without page buttons

Choose **Media Servers → All**. The first visible group showed `1 - 9 of 531`. Scroll down repeatedly: CA brings later cards into the same scrolling view. The counter moved to `19 - 27 of 531` and then `49 - 57 of 531`. There is no **Next page** button to press. This is the virtual paging behavior: CA keeps a manageable set of cards on screen while the scroll position moves through the larger result set.

![Media Servers at the start of the result list](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/48-media-start.jpg)

![Media Servers after scrolling down](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/49-media-scroll.jpg)

![Media Servers farther down the same list](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/50-media-deeper.jpg)

The same card controls work wherever a card appears. The number at the top tells you which part of the filtered list is in view; it is not a separate page number. On Unraid 7.2 or newer, long lists sorted by name or by date added also show the current letter or month near the top while you scroll, like the **B** above. On a phone it shows only while you drag the scrollbar.

## 4. Read a card before installing

The **Spotlight** row is a useful place to see the full app details. This walkthrough opened **SearXNG** from Spotlight. Its details panel shows the app type, description, spotlight note, links to the project, support, and image registry, the maintainer, download information, and other metadata. **Pin** saves the app to Pinned Apps. Below it, **All Apps** and **Profile** lead to more apps by that maintainer, and **Favourite** [adds the repository to your favourites](#add-favourite-repositories).

![SearXNG Spotlight details panel](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/41-spotlight-details.jpg)

Use **Details** when you want to check an app's description, requirements, repository, or install route. **Install** is the next action only after those details make sense for your server.

The app's name stays at the top while you scroll the panel. Anything the app needs before you install it is in **Additional Requirements**, which has a red border. If there is a comment about the app, such as a note that it runs in privileged mode, CA also shows it before the install starts.

![Details panel for frigate with Additional Requirements in a red border](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/37-requirements.jpg)

### README and change log

The panel shows the app's README and change log. **Show More** opens the whole text in place, and **Show Less** closes it again.

- **ReadMe:** if the app does not link to a README, CA shows the one from its GitHub repository. **View ReadMe** opens it in a large popup, laid out much as it is on GitHub. The arrow at the top right opens it on GitHub itself.
- **Change Log:** for a container, CA shows the release notes of its GitHub project. If there are none, it shows the changes listed in the template.

A README or change log that cannot be loaded is left out.

![MKVToolNix README in the large popup](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/36-readme-popup.jpg)

![MKVToolNix change log with release notes from GitHub](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/35-change-log.jpg)

**Image built** or **Last Update** in the panel's **Details** section shows how recent the container image is.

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

### If the app's Docker network does not exist

Some apps are set up to use their own Docker network, so that containers can find each other by name. If you already have that network, CA keeps it. If you do not, CA changes the app to a network you do have, normally `br0`, and tells you.

![Network changed popup offering to create the immich_internal network](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/32-network-changed.jpg)

In this capture, **immich-machine-learning-cpu** needs a network called `immich_internal`.

- **Create network** creates it and puts the app on it. Choose this when several apps have to talk to each other, as the Immich containers do.
- **No** keeps the replacement network. You can still pick another one in the form. If the popup says the network was changed to `none`, the app has no network until you do.

CA never creates a network without asking. It uses Docker's default settings for the new network. It cannot create one that belongs to a network card, such as `eth0` or `br5`, or one with capital letters in its name. If an app shares the network of another container, install that container first.

### After you click Apply

The walkthrough stopped at this form; it did **not** apply the SearXNG template. This normal single-Docker path is an Unraid install handoff, so its log is added to CA's Install Logs when it finishes, if you are still on the page (Unraid 7.4 or newer). For an installed container, use its **Manage** action or Unraid's **Docker** tab to operate it.

## 7. Search Docker Hub from CA

Search CA for `blah`. CA showed **No Matching Applications Found**. The **DockerHub** button is still present beside the search box; it is available on searches even when CA does have matches. Click it to run the same search against Docker Hub.

![CA search for blah with no catalog matches and the DockerHub button](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/52-blah-no-results.jpg)

The Docker Hub results appeared as cards in CA. In this capture the second card is **kglueck/blah**. Click **Install** on that card to let CA build a container template from the image information. The card's separate **Docker Hub** link opens the third-party registry page. If the same image is also in CA's own catalog, the card has a **Show in Apps** button as well, which opens that app.

You can also start from an app: **Search Docker Hub** in a container's details panel searches Docker Hub for its image name.

![Docker Hub search results inside CA including kglueck/blah](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/53-blah-dockerhub-results.jpg)

On **Add Container**, scroll all the way down to review what CA filled in. For `kglueck/blah`, CA automatically added the image's exposed **port 5000** and its declared variables. CA also fills in declared paths when an image exposes them; this particular image had **no Path entries** to add. Check the generated fields against the image's documentation before applying it. Opening this form did not install the container; **Apply** would do that.

![Bottom of the generated kglueck/blah Add Container form showing port 5000 and variables](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/27-blah-generated-template.png)

## 8. Install several saved Docker apps through CA

This part was carried out on the test server. Open **Previous Apps → Docker**, tick the checkboxes for the saved apps you want, then click the bottom **Install 2 Selected Applications** button. We selected **binhex-makemkv** and **Terraria**.

![Two Docker apps selected in Previous Apps](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/07-previous-selected.png)

CA then asks for confirmation. The prompt explains that it uses each app's most recently saved template **without asking you to edit its fields**. After **Yes, Install Them**, the **Install Applications** popup reported **In Progress** while the images were pulled and the containers were created. This is the actual installation, not a mockup.

![CA installing both selected Docker apps](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/08-multi-install-progress.png)

When the batch finished, both install commands reported success and the apps appeared in **Installed Apps**. CA checks this for you: if anything is missing afterwards, **Some applications did not install** names the apps, and closing it opens the Install Logs on Unraid 7.4 or newer. The check confirms that the apps are there; it does not prove an app is healthy or configured the way you want. Check the app's status and settings before relying on it.

**Saved-template check:** this batch reused saved values, including empty VNC/game password fields and published host ports. Review those settings in Unraid before exposing either service beyond your trusted network. The log includes saved paths and ports. Review those values for your own server before repeating a batch install.

### Networks and ports are checked first

Before it installs anything, CA checks that the Docker networks the apps use exist.

- **Create missing networks?** lists each missing network and the apps that need it. **Create** makes the networks and carries on. **No** skips those apps and installs the rest.
- **Network not available** lists apps on a network CA cannot create, or that share the network of a container you do not have. CA skips them and installs the rest.

![Network not available dialog listing two apps that share the network of netdata](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/33-network-not-available.jpg)

In this capture, both apps share the network of **netdata**, which was not installed. If you tick netdata as well, CA installs it first and the others can use it.

With **Adjust Ports** on, CA also skips apps whose ports are already in use, and lists them. To install a skipped app, open its details and use **Edit** to change its network or ports.

### Reinstall one app

Open the details of an app you had before.

![MKVToolNix details panel with Reinstall, Edit, Default Install and Remove buttons](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/34-previous-app-panel.jpg)

| Button | What it does |
| --- | --- |
| **Reinstall** | Installs the app from your saved template straight away, without opening the form. It makes the same network and port checks as a batch. |
| **Edit** | Opens your saved template in the form, so you can change it first. CA does not replace a missing network here: create it when CA asks, or choose another before you click **Apply**. |
| **Default Install** | Opens the form with the app's original values instead of yours. |
| **Remove** | Deletes your saved template. The app leaves Previous Apps, and your settings for it can no longer be reinstalled. |

If CA says **Unavailable until feed downloads**, wait a moment and try again. CA is still downloading the full list of apps.

## 9. Read CA's Install Logs

Install Logs need Unraid 7.4 or newer. Older versions do not show the button.

Click **Install Logs** above the catalog. The same list opens from **Info**, and from the Install Logs icon in Unraid's header on every page, which shows once there is a log. It lists what ran, newest first: the time, with how long it took when that is known, whether it finished or failed, the apps, and where it was started: Community Applications, Docker's **Add Container** or **Update Container** form, or the Unraid tab, such as **Plugins**. Failed ones are marked in red.

![Install Logs list with time, result, action and source](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/30-install-logs-list.jpg)

Click a line to read its full output, and **Done** to go back to the list. **Done** on the list closes the dialog.

CA keeps each log for at least 24 hours and deletes older ones the next time it saves a log. A restart of the server also clears them. A container's log includes its full `docker run` command, which can contain passwords. Check it before you share it.

![Output of a plugin install in Install Logs](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/31-install-log-output.jpg)

**What belongs in this log:** everything Unraid runs as a task, wherever you start it: installs and updates in CA, updates on the **Docker** and **Plugins** pages, and VM tasks. It also lists a single Docker app you install or edit through Unraid's **Add Container** or **Update Container** form, saved when its output ends. Leaving that page before then does not save its log. A task's log is saved while an Unraid page is open in a browser. If none is open when a task finishes, the next page you open saves it, unless the task was dismissed or finished more than 24 hours ago. **Info → Logs** is a different diagnostic view.

## 10. Check installed apps and resource use

Open **Installed Apps → All** to see plugins and containers together, or choose **Docker** or **Plugins**. Cards offer **Details** and **Manage**. A container shows **Running** or **Stopped**; a plugin shows **Installed**. A badge can also say **Update Available** or **Deprecated**, so look at the card state before acting.

To uninstall several apps at once, tick their checkboxes and click **Uninstall Selected Applications** below the cards. Your selection is kept while you switch between **All**, **Docker**, and **Plugins**, and you see the names of the selected apps before anything is uninstalled. An app without a checkbox cannot be uninstalled from its card either, such as Community Applications itself, Tailscale, or the language in use. Community Applications and Tailscale can only be uninstalled from Unraid's own **Plugins** page.

![Installed Docker apps with Running and Stopped badges](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/39-container-states.jpg)

For live resource information, open **Installed Apps → Docker → frigate → Details**. The **Summary** tab uses four dial-style gauges for the container's CPU, Unraid host CPU, memory, and network traffic. These numbers are live readings; the screenshot's values are just one moment on the test server.

![frigate details with CPU, host CPU, memory, and network dials](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/44-usage-dials.jpg)

Choose **CPU** for a history graph comparing the container and host. **Memory** and **Network I/O** have their own tabs. The dials answer “what is happening now?” while the graph shows how the reading changed over time. If you do not see them, turn on **Display usage graphs** in [Settings](#13-adjust-cas-own-settings); it needs Unraid 7.2 or later.

![frigate CPU history graph](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/45-cpu-history.jpg)

## 11. Handle updates in Action Centre

Open **Action Centre** to see items that need attention. In this capture it showed one deprecated plugin and two Docker apps with **Update Available** badges. Tick the update checkboxes and use **Update Selected Applications** when you are ready, or use **Select All** and **Clear** to manage the selection. Deprecated, blacklisted, and incompatible apps without an update have a checkbox too: tick them and use **Uninstall** to remove them together. Community Applications and Tailscale never get an uninstall checkbox. The screenshot documents the controls; no update was run during this walkthrough.

![Action Centre with update checkboxes and batch actions](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/17-action-centre.png)

### Remove orphaned images

An orphaned image is a Docker image that no container uses, such as one left behind by an app you removed. It takes up space, and is needed again only if something starts a container from it. **Action Centre** lists these images below the apps, and also opens when they are the only thing there.

![Orphaned Images list in Action Centre with two images selected](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/54-orphaned-images.jpg)

Each row shows the image's size and age, and the app it came from when CA can tell. The space you get back can be less than the total shown, because images can share parts.

- **Remove** deletes one image after you confirm. To delete several, tick them or use **Select all**, then click **Remove selected**. An app that needs a removed image has to download it again.
- **Keep** hides an image from Action Centre without deleting it. Use it for an image that a tool or script starts only when needed. For an image with a tag, such as `registry:2`, newer versions with the same tag stay hidden too.
- **Show again**, below the list, brings back the images you kept. When everything is kept, Action Centre can be hidden, so [Settings](#13-adjust-cas-own-settings) also has a **Clear** button for them.

CA does not list or remove an image that a container uses, even when that container is stopped.

## 12. Pin apps and choose favourite repositories

**Pin** in an app's details panel adds that one app to **Pinned Apps**. A **favourite** is a whole repository: all of its apps show under **Favourite Repo**. You can have as many of both as you like. Both get a badge on their cards and in the details panel, and both [come first in searches and categories](#which-apps-come-first).

The **Repositories** view shows a card for each repository, with your favourites first. **Details** opens a profile with its description, links, and catalog statistics. **See All Apps** then lists that repository's apps.

![Repository cards in CA, with the two favourites first and their checkboxes ticked](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/58-repositories.jpg)

### Add favourite repositories

There are two ways to add them. Use the one that suits where you are.

**From the details panel, one at a time.** Open **Details** on any app and click **Favourite**, next to **All Apps** and **Profile**. The button in a repository's own profile does the same. It is saved straight away, and the button turns orange. Click it again to remove the favourite.

![Details of homeassistant with the Pin and Favourite buttons on and both badges at the top](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/60-favourite-from-app.jpg)

![linuxserver repository profile with the Favourite button on](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/61-repository-details.jpg)

**From any list of repositories, several at once.**

1. Open **Repositories**. During a search, it lists only the repositories of the apps that were found.
2. Tick the repositories you want. Your favourites are already ticked; untick one to remove it.
3. Click the button at the bottom of the screen. It says what it will do, such as **Add 2 to favourites** or **Add 2, Remove 1 from favourites**. Nothing is saved until you click it. Do that before you search again, click **More Results**, or open another list, because those clear the ticks you have not saved.

![Repositories found by a search for plex, with two more ticked and the Add 2 to favourites button](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/59-favourite-checkboxes.jpg)

The new favourites then move to the top of the list. Favourites that are not in the list on screen stay as they are.

If you had a favourite repository in an older version of CA, add it again. It is not carried over.

## 13. Adjust CA's own settings

Click **Settings** above the catalog. These are CA display and behavior preferences, separate from the settings of any Docker container or plugin.

![Community Applications settings panel with the Save, Exit and Default buttons](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/62-settings.jpg)

**Save**, **Exit**, and **Default** are at the top of the panel. **Exit** changes to **Cancel** while you have unsaved changes. The old **Limit search results** setting is gone: every search now [starts limited](#limited-results-and-more-results), and **More Results** shows the rest.

| Setting | What it does |
| --- | --- |
| **Allow install of second instance** | Offers a reinstall option on apps you already have, so you can add another copy using the template's default values. |
| **Allow CA to check for updates to applications** | Checks for app updates in the background. |
| **Display usage graphs** | Shows the dials and graphs described in [section 10](#10-check-installed-apps-and-resource-use). Unraid 7.2 or later. |
| **Autoplay videos** | Plays videos automatically in the media popup, and as muted previews in the details panel. |
| **Use Cloudflare CDN** | Uses an alternative source for the application feed. |
| **Hide Deprecated Applications** | Hides deprecated apps from the catalog. They still show in Installed Apps and Previous Apps. |
| **Hide Incompatible Applications** | Hides apps marked as incompatible with your Unraid version. |
| **Disable Featured Applications** | Removes the featured row from Home. |
| **Home page order** | Changes the order of the rows on Home. See below. |
| **Kept orphaned images** | **Clear** forgets every image you chose to [keep](#remove-orphaned-images), straight away. It shows only when you have kept one. |
| **Adjust Ports** | Changes a suggested host port that is already in use when you install an app. |
| **Enable developer mode** | Unlocks developer features. Not recommended for general use. |
| **Delete all setting files** | Resets CA completely. This also removes your pinned apps, favourite repositories, and list of kept images. |

### Save or cancel your changes

Apart from **Clear** for kept images, nothing changes until you click **Save**, which saves everything in the panel and then reloads the page. **Save** is available only when you have changed something.

The red button next to it depends on whether you have changed something:

- **Exit** closes the panel. It shows while there is nothing to save. Clicking outside the panel does the same.
- **Cancel** undoes your changes and leaves the panel open. The button then says **Exit** again. Clicking outside the panel does nothing while you have unsaved changes.

Pressing Escape does not close the panel.

**Default** puts the settings back to their defaults, and is available only when something differs from them. Click **Save** afterwards to keep the result.

### Change the order of the Home rows

1. On **Home page order**, click **Change**.
2. Drag the rows into the order you want. You can also select a row and move it with the up and down arrow keys.
3. To go back to CA's own order, click **Default**.
4. Click **Save** to keep the order shown. **Cancel** undoes your changes, and **Exit** closes the popup.
5. Click **Save** in the settings panel as well. The new order is not stored until you do.

![Home page order popup with Random Apps moved up the list](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/63-home-page-order.jpg)

The new order applies to the rows on the Home page and to the menu under **Home**. The featured row is listed only when there are featured apps and **Disable Featured Applications** is off.

## 14. Find information and diagnostics

Use **Info** above the catalog for CA's version and these buttons:

| Button | What it opens |
| --- | --- |
| **ReadMe** | This guide. |
| **Statistics** | Information about the catalog, and **Clear Cache**. |
| **Changes** | CA's own change log. |
| **Logs** | CA's diagnostic log, for reporting a problem with CA. |
| **Install Logs** | The logs described in [section 9](#9-read-cas-install-logs). It shows only once there is a log. |
| **Help** | CA's support topic on the Unraid forum. |

![Info panel with its row of buttons](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/40-info.jpg)

**Clear Cache** at the bottom of **Statistics** deletes CA's temporary files, reloads the page, and downloads the catalog again. Try it when CA shows old or wrong information. It starts as soon as you click it, except while the catalog is still downloading, when it does nothing. Your settings, pinned apps, and installed apps are not affected.

![CA Statistics view with the Clear Cache button](https://raw.githubusercontent.com/unraid/community.applications/next/docs/images/38-statistics.jpg)

If an install fails, start with **Install Logs** on Unraid 7.4 or newer. On older versions, look at the output in the install window before you close it. The **Support** link in the app's details is the next place to check app-specific requirements.

### If CA runs out of memory

CA raises its own memory limit, reloads, and carries on. A warning then stays on the page. Click **Download logs** on it and report the problem, because the higher limit is only a workaround. You can close the warning with **×**, but it comes back after the next catalog update for as long as the higher limit is in use. The limit goes back to normal when the server restarts or CA is updated. CA raises the limit at most twice; after that it shows an error instead.

## 15. Use CA on a phone or in a narrow window

On Unraid 7.2 or newer, CA changes its layout when the window is less than 1024 pixels wide:

- Unraid's header is hidden to leave more room for apps.
- Unraid's banner messages, such as an available update, show as one line at the top.
- The left navigation becomes a menu. When there is a CA update, **Install Update** shows above **Home** and opens the **Plugins** tab.

On the narrowest screens, below 768 pixels, Install Logs is not in the top row. Open it from **Info** instead.

---

### About this capture

The screenshots show test servers on 12, 27, and 29 December 2026 and 2 January 2027. Those from 27 December use Unraid OS 7.4.2-rc.1.1 and CA 2026.12.27, and cover Home, Media Servers, the searches for `blah`, the details of SearXNG and frigate, the README and change log, the network messages, the details of a previous app, Install Logs, the container badges, the usage dials and graph, Info, and Statistics. The one from 29 December is the orphaned images list, using Unraid OS 7.4.2-rc.1.2. Those from 2 January use Unraid OS 7.4.2-rc.2, and cover the other searches, the repositories and favourites, the settings panel, and the **Home page order** popup. Controls that only CA's developers see were hidden for them. Some older screenshots show an earlier layout, with a yellow beta banner, four cards in a row, and names on the **Install Logs**, **Info**, and **Settings** buttons.

Names, paths, ports, and catalog data are examples. The only apps installed for the walkthrough were the two saved Docker apps in section 8. SearXNG, kglueck/blah, and immich-machine-learning-cpu were opened to their Unraid templates but not applied, and none of these steps created a network or installed a plugin or update. The Install Logs capture also lists other installs, uninstalls and updates that were done on the test server that day.
