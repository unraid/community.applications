# Community Applications: a visual walkthrough

Community Applications (CA) adds the **Apps** tab to Unraid. You use it to find, install, update and remove Docker apps and plugins.

This guide covers the release version of CA. The screenshots come from a running server on 29 December 2026, with Unraid OS 7.4.2-rc.1.1 and CA 2026.12.29a. App names, counts and rankings change over time.

## Start here

CA needs Unraid 6.12.0 or newer, and a server with at least 4 GB of memory. To install Docker apps, the array must be started and Docker must be turned on. Without them, you can only install and manage plugins.

Open **Apps** in the Unraid navigation bar.

The first time you open it, CA shows two notices:

1. **Disclaimer.** You cannot install anything until you click **I Understand**.
2. **Plugins.** This explains that a plugin has full access to your server. Install plugins only from authors you trust.

There are two main kinds of app:

- **A Docker app** opens Unraid's **Add Container** form. You check the settings, then apply them.
- **A plugin** has no form. It installs in a window that shows its progress.

| I want to | Go to |
| --- | --- |
| Find an app | [Search](#2-search-for-an-app) or [browse a category](#3-browse-a-category) |
| Check an app before I install it | [Read a card and its info panel](#4-read-a-card-and-its-info-panel) |
| Install one app | [Install a Docker app](#6-install-a-docker-app) or [install a plugin](#7-install-a-plugin) |
| Install something CA does not list | [Search Docker Hub](#8-search-docker-hub) |
| Put back apps I had before | [Reinstall previous apps](#9-reinstall-previous-apps) |
| Update or remove an app | [Manage installed apps](#10-manage-installed-apps) and [the Action Centre](#11-check-the-action-centre) |
| Change how CA works | [Settings](#13-change-cas-settings) |
| Get help | [Statistics, change log and debugging](#14-find-statistics-the-change-log-and-debugging) |

## 1. Find your way around

**Home** shows rows of apps. Scroll a row sideways to see more of it. Click **SHOW MORE** beside a row's description to open its full list.

![CA Home with the left menu, the search box, and the Recently Added and Spotlight Apps rows](docs/images/release/01-home.jpg)

The rows on Home are **Recently Added**, **Spotlight Apps**, **Top Trending Apps**, **Top New Installs**, **Most Popular Plugins** and **Random Apps**. A **Featured Applications** row appears at the top when there is something to feature.

The left menu has these entries:

| Entry | What it does |
| --- | --- |
| **Try The Beta** | Offers the [beta version of CA](#15-try-the-beta). It shows only when a beta is available. |
| **Home** | Returns to the rows above. |
| **Installed Apps** | Lists what is installed now. Choose **Docker** or **Plugins** to narrow the list. |
| **Previous Apps** | Lists apps you had before and can install again. Choose **Docker** or **Plugins** to narrow the list. |
| **Pinned Apps** | Lists apps you pinned. It is grey until you pin one. |
| **Favourite Repo** | Lists the apps from your favourite repository. It is grey until you choose one. |
| **Action Centre** | Lists installed apps that need your attention. It shows only when there is at least one. |
| **Categories** | Lists apps by purpose, from **AI** to **Tools / Utilities**. |
| **All Apps** | Lists every app. |
| **Repositories** | Lists the people and groups who publish apps. |

The bottom of the menu has **Settings**, **Statistics**, **Credits**, **Support**, the CA version, **Change Log** and **Debugging**.

![The bottom of the left menu, from All Apps to Debugging](docs/images/release/02-left-menu-bottom.jpg)

## 2. Search for an app

Type at least three letters in the search box. CA suggests search terms that contain those letters. Click a suggestion, or press Enter to search for what you typed. The results do not change until you do one of these.

![Search suggestions for the letters sear](docs/images/release/03-search-suggestions.jpg)

Here is the search for `searxng`. **SearXNG** is first because its name matches.

![Search results for searxng](docs/images/release/04-search-results.jpg)

- Categories with no matching apps turn grey. Click any other category to see only the matches in it.
- If only one app matches, CA opens its info panel for you.
- Click the **×** in the search box to clear the search and return to Home.
- **DockerHub** runs the same search on [Docker Hub](#8-search-docker-hub).

## 3. Browse a category

Click a category in the left menu. **Media Servers** opens a list with its own smaller categories: **Books**, **Music**, **Photos**, **Video** and **Other**.

![The Media Servers category, showing apps 1 to 12 of 504](docs/images/release/05-category.jpg)

The bottom of the list shows where you are, such as `Displaying 1 - 12 (of 504)`. Click a page number or an arrow to move. The left and right arrow keys also change the page.

Use **Sort By** to order the list by name, downloads or date added. Use **Results Per Page** to show 12, 24, 48 or 96 apps at once. CA remembers the number you choose.

![The Results Per Page menu with 12, 24, 48 and 96](docs/images/release/06-results-per-page.jpg)

## 4. Read a card and its info panel

Each card shows the app's name, repository, category and a short description. A small icon shows whether it is a Docker app or a plugin. The buttons are:

- **Info** opens the info panel. Clicking an empty part of the card does the same.
- **Support** lists the app's links. Which links you see depends on the app. If there is only one, the button opens it straight away.
- **Install** installs the app. If you already have the app, this button is **Actions**.

![The Support menu with Read Me First, Project, Discord, Support Forum and Registry](docs/images/release/07-support-menu.jpg)

A coloured corner tells you something important about the app:

| Corner | Meaning |
| --- | --- |
| **INSTALLED** | The app is on your server. |
| **UPDATED** | The app is on your server and an update is available. |
| **OFFICIAL** | It is an official container. |
| **Digitally Signed** | The container is digitally signed. |
| **Template** | You see this in [Docker Hub results](#8-search-docker-hub). CA already has this app. |
| **LIMETECH** | It comes from Lime Technology, the makers of Unraid. |
| **BETA** | The author marks it as a beta. |
| **Deprecated** | The app is no longer recommended for new installs. |
| **Incompatible** | It does not work with your version of Unraid. |
| **Blacklisted** | It has been blocked from CA. |

### The info panel

The info panel has everything CA knows about the app. This is **SearXNG** from the **Spotlight Apps** row.

![The top of the SearXNG info panel](docs/images/release/08-info-panel.jpg)

**Pin App** adds the app to **Pinned Apps**, so you can find it again later. **Why we picked it** appears only for apps that were in the monthly spotlight.

Scroll down for the **Maintainer** and **Trends** sections. **All Apps** lists everything from that maintainer. **Profile** opens their [repository profile](#12-browse-repositories).

![SearXNG details, maintainer and download trend](docs/images/release/09-info-panel-details.jpg)

Read **Additional Requirements** before you install. It lists what the app needs first, such as a driver or another app.

![The frigate info panel with its Additional Requirements](docs/images/release/10-additional-requirements.jpg)

Some apps also have a **Change Log**. Not every author keeps it up to date.

![The Change Log in the User Scripts info panel](docs/images/release/11-change-log.jpg)

To close the panel, click **CLOSE**, click outside the panel, or press Escape.

## 5. Look at pictures and videos

Some apps have pictures or videos in the info panel. Click one to enlarge it. This picture is from **User Scripts**.

![An enlarged picture of the User Scripts page](docs/images/release/12-picture.jpg)

A video opens in a player on the same page.

![The User Scripts video in its player](docs/images/release/13-video.jpg)

Click **CLOSE** to return to the info panel. To see another picture or video, click it there.

## 6. Install a Docker app

Click **Install** on the card or in the info panel. CA opens Unraid's **Add Container** form with the app's settings filled in.

![The Add Container form for SearXNG](docs/images/release/14-add-container.jpg)

Check the name, network, ports and paths. Then click **Apply** at the bottom of the form. Nothing is installed until you do.

Some apps show a message or a question first:

- **Attention** shows the app's requirements or a note about the app. Click **OK** to continue. You see it when you click **Install** on the card, because the info panel already shows this information.
- **Choose A Branch To Install** appears when the app has more than one version. Pick the one you want.

**Attention** also warns you when a port the app uses is already taken. You see this warning from the card and from the info panel. CA does not change the port for you. Change the host port in the form before you apply it.

![The Attention warning about ports that are already in use](docs/images/release/15-ports-in-use.jpg)

CA adjusts some settings to suit your server before it opens the form. For example, if the app asks for a pool you do not have, CA uses one that you do. Always check the paths and the network before you apply.

## 7. Install a plugin

Click **Install** on a plugin's card. A window shows the progress and tells you when it is done. There is no form to fill in. Some plugins show an **Attention** message first. Click **OK** to continue.

If another plugin is still installing, CA shows **Installation already in progress**. Wait for that one to finish, then try again. **Clear Flag** makes CA forget the other install and start yours. Use it only when you are sure nothing is installing.

After the install, click **Actions**, then **Settings**, to set up the plugin. Plugins without a settings page do not have this entry.

## 8. Search Docker Hub

Docker Hub has many images that CA does not list. First search CA as usual. In this example, CA has no match for `hello-world`.

![No matching applications in CA for hello-world](docs/images/release/16-no-match.jpg)

Click **DockerHub** to run the same search there. Click **Apps** to return to the CA results.

![Docker Hub results for hello-world](docs/images/release/17-docker-hub.jpg)

- **Docker Hub** opens the image's own page. Read it first, because these images have not been set up for Unraid.
- **Similar** searches CA for apps with that name. It takes you out of the Docker Hub results.
- **Install** starts the install.

A green **Template** corner means that CA already has this app. These cards have **Actions** in place of **Install**. Click **Actions**, then **Show Template**, and install the app from there. It is easier to set up.

When you click **Install**, CA asks how to fill in the form:

![The Determine configuration question with Yes and No](docs/images/release/18-determine-configuration.jpg)

- **Yes** downloads the image and creates a test container to find its paths, ports and variables. CA does not start the container, and deletes it afterwards.
- **No** opens a basic form. You add the paths, ports and variables yourself.

This is the form after choosing **No**. It has no ports or paths yet.

![The basic Add Container form for a Docker Hub image](docs/images/release/19-docker-hub-template.jpg)

Whichever you choose, compare the form with the image's page before you click **Apply**.

## 9. Reinstall previous apps

**Previous Apps** lists apps you once had. For a Docker app, Unraid keeps your settings, so you do not have to enter them again.

To install one app, click **Actions**, then **Reinstall**.

To install several, tick the box on each card. The buttons at the bottom of the page then become active.

![Previous Apps with two apps ticked and the buttons at the bottom](docs/images/release/20-previous-apps.jpg)

Click **INSTALL 2 SELECTED APPLICATIONS**. The number changes with your selection. CA asks you to confirm:

![The question that confirms the install of one Docker app and one plugin](docs/images/release/21-install-selected.jpg)

CA installs the Docker apps with the settings you last saved. You do not see the form for each one. CA does not check for port conflicts here, so check for those first.

**DELETE** removes the ticked apps from this list. For a Docker app, it also deletes your saved settings. You cannot get them back.

## 10. Manage installed apps

**Installed Apps** lists everything on your server. This is **Installed Apps** with **Docker** chosen.

![Installed Docker apps](docs/images/release/22-installed-apps.jpg)

Click **Actions** on a card to see what you can do with the app.

![The Actions menu for the netdata container](docs/images/release/23-actions-menu.jpg)

| Action | What it does |
| --- | --- |
| **WebUI** | Opens the app's own web page. The container must be running. |
| **Update** | Installs the update. It shows only when there is one. |
| **Edit** | Opens the container's settings. |
| **Settings** | Opens a plugin's settings page. |
| **Uninstall** | Removes the app. For a Docker app, this removes the container and its image. The files in its folders, such as its appdata folder, stay on your server. |

The same menu is in the info panel. This is the menu for a plugin:

![The Actions menu for the User Scripts plugin](docs/images/release/24-plugin-actions.jpg)

An app that you uninstall moves to **Previous Apps**, so you can install it again later. Blacklisted apps do not appear there. Incompatible plugins do not either, unless you turn off **Hide Incompatible Applications** in [Settings](#13-change-cas-settings).

## 11. Check the Action Centre

The **Action Centre** lists installed apps that have an update, or that are deprecated, incompatible or blacklisted. If nothing needs your attention, the menu does not show it.

![The Action Centre with one deprecated plugin](docs/images/release/25-action-centre.jpg)

Tick the apps you want to update, then click **UPDATE SELECTED APPLICATIONS**. In this example, the app is deprecated but has no update, so there is nothing to tick.

If an app has an update, its corner says **UPDATED**. For any other reason, open the info panel and read **Attention**.

![The info panel for a deprecated plugin, with the reason under Attention](docs/images/release/26-action-centre-panel.jpg)

## 12. Browse repositories

A repository is a collection of apps from one person or group. Click **Repositories** to see them all.

![The list of repositories](docs/images/release/27-repositories.jpg)

Click **Info** to open a repository's profile. It has a description, links, and the number of apps and downloads.

![The profile of the linuxserver repository](docs/images/release/28-repository-profile.jpg)

- **See All Apps** lists the repository's apps.
- **Favourite** makes it your favourite repository. **Favourite Repo** in the left menu then lists its apps. You can have one favourite at a time.
- **Donate** opens the page where you can support the author.

## 13. Change CA's settings

Click **Settings** near the bottom of the left menu. Click **APPLY** to save a change.

![CA's settings page](docs/images/release/29-settings.jpg)

| Setting | Default | What it does |
| --- | --- | --- |
| **Hide Deprecated Applications** | Yes | Leaves deprecated apps out of the lists of available apps. Apps you have, or had before, still show. |
| **Hide Incompatible Applications** | Yes | Leaves out apps that do not work with your version of Unraid. |
| **Allow install of second instance** | No | Adds an action that installs another copy of a Docker app you already have. |
| **Allow CA to check for updates to applications** | Yes | Checks for updates when you open **Apps**, at most once an hour. |
| **Allow CA to send any emergency notifications** | No | Scans your server from time to time. It warns you about malware, critical security problems, and apps that can seriously harm your server's operation. |
| **Disable Featured Applications** | No | Hides the **Featured Applications** row on Home. |
| **Use CloudFlare CDN** | No | Downloads the list of apps through Cloudflare. Try it if the normal download fails. |
| **Enable developer mode** | No | Adds extra features for developers. Leave it off unless you write app templates. |

**DOWNLOAD LOG** appears when CA has a log. **Support Thread** opens CA's thread on the Unraid forum.

## 14. Find statistics, the change log and debugging

**Statistics** shows how many apps and repositories CA has, and when the list last changed. Click a blue entry to see what is behind the number.

![CA statistics](docs/images/release/30-statistics.jpg)

These entries are also at the bottom of the left menu:

- **Change Log** lists what changed in each version of CA.
- **Support** opens CA's thread on the Unraid forum.
- **Debugging** downloads a zip file with CA's log and your server's PHP error log. Attach it when you ask for help.

If CA shows **Download of appfeed failed**, your server could not download the list of apps. Check the server's DNS settings, and its date and time. If both are correct, turn on **Use CloudFlare CDN** in [Settings](#13-change-cas-settings).

## 15. Try the beta

**Try The Beta** installs the next version of CA, which has a new interface. CA asks you to confirm first.

![The Try The Beta question](docs/images/release/31-try-the-beta.jpg)

The beta has its own guide: [the visual walkthrough for the beta](https://github.com/unraid/community.applications/blob/next/README.md).

## 16. Use CA on a phone

On Unraid 7.2 or newer, CA fits a small screen. Tap **»** beside the search box to open the menu, and **«** to close it. The info panel covers most of the screen.

![CA on a narrow screen: Home, the open menu, and an info panel](docs/images/release/32-phone.jpg)

**Results Per Page** is not available on a small screen. Each page has 12 apps. Opening CA on a small screen also sets **Results Per Page** back to 12 on your computer.

## About this capture

- The phone screenshots come from a narrow browser window on a computer.
- No app was installed, updated or removed for these screenshots. Every question was answered with **Cancel**, except the Docker Hub one, which was answered with **No**. No form was applied.
- To report a problem or suggest a change, see [CONTRIBUTING.md](CONTRIBUTING.md).
