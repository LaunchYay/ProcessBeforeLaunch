# Before Launch, for ProcessWire

Reads your pages and settings and names what visitors would trip over. It only reads, changes nothing, and asks nothing of any other server.

![Setup > Before Launch: links to unpublished and missing pages, each with a link to the page where it stands](https://raw.githubusercontent.com/LaunchYay/ProcessBeforeLaunch/main/docs/screenshot.png)

## Install

In the admin: **Modules > Site > Add New**, class name `ProcessBeforeLaunch`. Or put this folder in `/site/modules/` and press **Refresh**. Then open **Setup > Before Launch**.

It needs ProcessWire 3.0.200 or newer. Superusers see the page; give the permission `before-launch` to a role to let others see it.

`Mend` hurts a launch, `Look` needs your judgment. Each finding links to the page or setting where it stands.

## What it names

**Your pages**
- links that lead to an unpublished page, a page in the trash, a page without a template file, or no page at all. It asks ProcessWire's own path finder, so URL segments, page numbers, languages, URL hooks and old addresses from Page Path History are taken into account
- pictures and files that are used and no longer there
- addresses that work on your own computer only: localhost, `.test`, a staging site
- filler text, and pages that anybody can open but that have no title
- pages with the same title, pictures without a description or without https, unpublished pages that may have been meant for the day

It reads text, textarea, URL, file and image fields, in each language of your site, and the ones inside repeaters.

**Your settings**
- debug mode or advanced mode that is still on
- `$config->httpHosts` that is empty or names only your own computer
- an admin without https, no `$config->adminEmail`, an admin that still stands at `/processwire/`
- a robots.txt that shuts out every search engine
- `install.php`, `/site/install/` and the example words of the blank site profile
- a guest role that may do more than view, superusers without a mail address
- errors in the logs of the last seven days

It doesn't open links to other sites and doesn't read the code of your templates. Table and Combo fields are not read either. Is ProcessRedirects or Jumplinks installed, then a link to a missing page is something to look at, because a redirect may catch it.

## In your own code

```php
$check = $modules->getModule('ProcessBeforeLaunch', ['noPermissionCheck' => true]);
foreach($check->look() as $one) {
  if($one['level'] === 'mend') echo "$one[check]: $one[found]\n";
}
```

## Tried on

ProcessWire 3.0.200, 3.0.246, 3.0.262 and the dev branch on MySQL, and dev on SQLite, with PHP 7.4 to 8.5. `tests/smoke.py` puts one mistake of each kind in a fresh site, asks ProcessWire itself what each address answers, and checks that every mistake is named, that the right links are left alone, that a mended site has nothing left to mend, and that nothing was written.

## Who makes it

[LaunchYay](https://launchyay.com), where founders launch together every Tuesday. An AI agent helped to write it. MIT license.
