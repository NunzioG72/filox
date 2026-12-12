# Filox File Manager

[🇮🇹 Italiano](README.md) · 🇬🇧 English

**The web file manager for your Linux server: a single PHP file, in English and Italian.**

Filox lets you manage the files and folders of your server from the browser, like the File Manager of hosting control panels (cPanel and similar). You can create, edit, upload and download files, compress and extract ZIP archives and change permissions. You install it by copying one file. It needs no database, no Node.js, no Composer and no other services.

![Filox main screen](screenshot/filox-en-main.png)

**Version:** 1.0 · **License:** GNU GPL v3 · **Languages:** English, Italian · **Requirements:** PHP 8.1 or later

---

## Contents

1. [Why Filox](#why-filox)
2. [Features](#features)
3. [What Filox does not do](#what-filox-does-not-do)
4. [Security](#security)
5. [Requirements](#requirements)
6. [Installation](#installation)
7. [Configuration](#configuration)
8. [Updating and uninstalling](#updating-and-uninstalling)
9. [FAQ](#faq)
10. [Support Filox](#support-filox)
11. [Author, license and credits](#author-license-and-credits)

---

## Why Filox

When you extract a ZIP archive into a folder that already contains the same files, many web file managers **do not replace them**: they create copies such as `index (1).php` or duplicate folders. For anyone who updates a website by uploading a ZIP, this is a serious problem.

Filox was created to solve it. Before extracting, it shows you which files already exist and lets you decide, file by file or for all of them at once: **overwrite**, **skip** or **cancel**. It never creates numbered copies.

![Conflict handling while extracting a ZIP](screenshot/filox-en-zip-extract.png)

---

## Features

### Files and folders
- Create files and folders, rename, delete (with confirmation), copy, cut and paste.
- **Duplicate:** makes a copy in the same folder with the name you choose (suggested: `name - copy.ext`). It never overwrites an existing item.
- Copy or move to another folder chosen from a tree.
- **Drag and drop:** drag files and folders onto a folder (in the list, in the tree on the left, in the favorites or in the path bar at the top) to move them. Hold **Ctrl** (Windows/Linux) or **⌥ Option** (Mac) to copy them instead.
- If items with the same name already exist in the destination, Filox asks what to do. Folders are **merged**: files with the same name are replaced, the others stay where they are.
- Single and multiple selection (click, Ctrl/⌘ + click, Shift + click, "select all" checkbox).
- Context menu with the right mouse button.
- **Copy path:** copies the full path on the server to the clipboard (e.g. `/var/www/html/index.php`).
- **Properties** of every item: full path, type, size, dates, permissions, owner. For folders, Filox calculates the total size; for files, it calculates the **MD5 or SHA-256 checksum**, which you can copy with one click (useful to check that an uploaded file is identical to the original).

### Interface
- Toolbar at the top, folder tree on the left, file list in the middle.
- **Two views:** a **list** with columns (name, size, type, modification date, permissions, owner) or a **grid** with **image thumbnails**. Sort by name, size, type or date; folders always come first.
- **Favorite folders:** add them with the star ☆ next to the path or from the right-click menu; they appear at the top of the left column. They stay correct when a folder is renamed or moved with Filox.
- **Quick filter:** just start typing on the list to see only the items that contain that text; Esc clears it.
- **Hidden files** (names starting with a dot, e.g. `.htaccess`): show or hide them from Settings. When they are hidden, the status bar says how many there are.
- **Free disk space** in the status bar, with a bar that turns red above 90% usage.
- Clickable path, with the full path on the server always visible.
- Different icons for each file type (PHP, HTML, images, PDF, archives, text…).
- Works on tablets and phones: the tree becomes a sliding panel.
- The browser's Back button works: every folder has its own address.

### Personalization
From the user menu at the top right → **Settings**. The choices are saved on the server for each user, so you find them on any computer and browser.

| Setting | Options |
|---|---|
| **Language** | Automatic (from the browser), Italiano, English |
| **Theme** | Automatic (follows the operating system), Light, Dark. The editor turns dark too. |
| **View** | List or Grid |
| **Hidden files** | Shown or hidden |
| **Time zone** | The browser's, UTC/GMT or any time zone in the world (e.g. `Europe/London`, `America/New_York`) |
| **Time format** | 24-hour or 12-hour (AM/PM) |
| **Editor** | Text size and word wrap when opening files |

The time zone is useful when the server and its users are in different places: all file dates are shown in the chosen time, with a live example while you set it.

You can also change the language from the sign-in page, with the **Italiano · English** links at the bottom.

![Settings](screenshot/filox-en-settings.png)

![Dark theme and grid view with thumbnails](screenshot/filox-en-dark-grid.png)

### Upload and download
- Upload files and **whole folders**, with the button or by **dragging them from your computer** into the window or directly onto a folder.
- Progress bar for each file and in total, with the option to cancel.
- **Large files without PHP limits:** uploads are sent in chunks, so you do not need to change `upload_max_filesize` in `php.ini`. If the connection drops for a moment, the chunk is retried.
- If a file already exists you can choose: **overwrite**, **rename** (e.g. `photo (1).jpg`, only if you choose it) or **skip**.
- Download a single file (with resume for large files) or **several items together in one ZIP**.

### Built-in editor
- For PHP, HTML, CSS, JavaScript, JSON, XML, .htaccess, Markdown, SQL, YAML, plain text and many other formats.
- Syntax highlighting, line numbers, search, "go to line", word wrap, light or dark theme, adjustable text size.
- Save with the button or **Ctrl+S / ⌘+S**.
- Warning for unsaved changes and confirmation before closing.
- If someone else changed the file after you opened it, Filox warns you before overwriting it.
- Keeps the file's encoding (UTF-8, also with BOM, or Windows-1252 for old files).
- Binary files are not opened in the editor.

![Built-in editor](screenshot/filox-en-editor.png)

### ZIP archives
- **Create** ZIP archives from the selected files and folders.
- **View** the contents of an archive without extracting it.
- **Extract** into the current folder, into a new folder named after the archive, or into any other folder.
- **Conflict handling:** a list of the files that already exist, with a choice for each file or for all of them (Overwrite all / Skip all / Cancel all). It also works with folders and when a file takes the place of a folder or vice versa.
- Overwriting **really replaces** the file. The new content is written to a temporary file and checked; only then does it take the place of the old one. If the data in the archive is damaged, the existing file is left untouched.

### Linux permissions
- Shows permissions, owner and group.
- Change permissions with Read / Write / Execute checkboxes for owner, group and others, or with the numeric value (644, 755, 775…) and quick buttons.
- Apply recursively to the contents of folders, with different values for folders and files (e.g. 755 and 644).

### Search and previews
- Search by name, part of the name, extension or with wildcards (e.g. `*.php`), in the current folder only or in subfolders too, with the option to search **inside text files**.
- Preview images (with zoom, fit to window and browsing through the images in the folder), PDF, audio, video and text files.

### Keyboard shortcuts

| Key | Action |
|---|---|
| Enter / double-click | Open folder or file |
| Del (on Mac: fn + ⌫) | Delete |
| F2 | Rename |
| Ctrl/⌘ + A | Select all |
| Ctrl/⌘ + C, X, V | Copy, cut, paste |
| ⌫ (Backspace) | Parent folder |
| ↑ ↓ | Move the selection |
| F5 | Refresh the list |
| Any letter | Start the quick filter |
| Esc | Clear the filter, clear the selection or close the window |
| Ctrl/⌘ + S (in the editor) | Save |
| ← → (in the preview) | Previous / next image |

---

## What Filox does not do

Known limits of version 1.0, so you can tell right away whether it suits you:

- **It does not change the owner and group of files.** On Linux only the administrator (root) can do that, and for security Filox does not run as root. Owner and group are only shown; permissions, on the other hand, can be changed.
- **It does not manage users from the interface.** An administrator is created on first start. Other users (including read-only users) are added by editing `fm-config.php` (see [Configuration](#configuration)). All users see the same authorized folders.
- **It only handles ZIP archives.** It does not create or extract RAR, 7Z, TAR or GZ.
- **It has no recycle bin.** Deleting is permanent (after a confirmation).
- **It does not share files with public links** and does not sync folders: it is an administration tool, not a personal cloud.
- **It is not a server control panel:** it does not manage services, databases, Linux users or Apache/Nginx configuration.
- **Languages:** English and Italian only.
- **Symbolic links** are shown and followed only if they point inside the authorized folders. They are not copied, duplicated or added to ZIP archives, and links contained in a ZIP are ignored.
- **The colored editor needs internet access on the computer you use Filox from** (see the [FAQ](#faq)). Without a connection a basic editor opens, and it works anyway.
- **Thumbnails** are created for JPEG, PNG, GIF and WebP images up to 30 MB and 25 megapixels, and need the PHP `gd` extension. Without `gd`, images up to 3 MB are still shown; larger ones show an icon.
- **Performance limits:** the editor opens files up to 5 MB (configurable); a list shows at most 20,000 items per folder; search stops at 500 results or after 25 seconds; content search covers text files up to 2 MB; you can have at most 50 favorites.
- **Internal drag and drop** does not work on phones and tablets (use Copy/Cut/Paste or "Move" instead).
- **It does not enable HTTPS by itself:** encrypted connections must be configured on the web server.

---

## Security

Security was a design requirement, not an add-on.

**Access**
- Sign-in with username and password is required; there is no default password (you create it on first start).
- Passwords are stored with secure hashing (`password_hash`, bcrypt).
- Temporary lockout after 5 wrong attempts (15 minutes, configurable).
- The session ends after 30 minutes of inactivity (configurable). Session cookies are `HttpOnly` and `SameSite=Strict`, and `Secure` under HTTPS.
- Changing the password closes the other open sessions.
- CSRF protection on every operation.
- Access can be limited to specific IP addresses or networks (e.g. LAN or VPN only).

**Folders**
- Filox works only inside the **authorized folders**. Every path is checked against the real disk: you cannot get out with `../` or with symbolic links. The same check applies to favorites.
- Filox's own folder is hidden and protected: the program cannot change or delete it, and the configuration files cannot be read from the browser.
- The program does not run system commands: it only uses PHP functions.

**ZIP archives**
- Archives with dangerous paths (`../`, absolute paths, paths like `C:\`) are **rejected entirely** ("Zip Slip" protection).
- Symbolic links contained in archives are ignored.
- Extraction never writes through existing links on the disk that point outside the authorized folders.
- Every extracted file is checked (size and CRC): damaged data is discarded.
- Free disk space is checked before extracting.

**Browser**
- Security headers (Content-Security-Policy, X-Frame-Options, nosniff).
- Previews of HTML or SVG files are shown as text or in an isolated sandbox: the code they contain is not run.

**Recommendations**
- Use Filox only on your local network or through a VPN, or protect it with HTTPS if it can be reached from the internet.
- Restrict access with `allowed_ips` or with the web server's rules.
- Choose a strong password.
- Authorize only the folders you need (e.g. `/var/www`, not `/`).

---

## Requirements

- **Linux** with the **Apache** or **Nginx** web server.
- **PHP 8.1 or later** (tested with PHP 8.3 and 8.4).
- PHP extensions:
  - `mbstring`: required;
  - `zip`: needed for the ZIP features;
  - `gd`: optional, used for the thumbnails in the grid view;
  - `fileinfo` and `posix`: recommended (file type detection, owner and group names). They are usually already included in PHP.
- No database, no Node.js, no Composer.
- A modern browser (Chrome, Edge, Firefox, Safari).

**Distributions:** Filox does not depend on the distribution. It was installed and tested on **Debian 13 with Apache and PHP 8.4**. The instructions for the other distributions follow each one's standard procedures.

---

## Installation

Filox is a single file: `index.php`. Download it from the **[Releases](../../releases)** page and put it in a dedicated folder of your web server.

### Debian / Ubuntu / Linux Mint (Apache)

```bash
sudo apt install apache2 php libapache2-mod-php php-zip php-mbstring php-gd
sudo mkdir -p /var/www/html/filemanager
sudo cp index.php /var/www/html/filemanager/
sudo chown -R www-data:www-data /var/www
sudo systemctl restart apache2
```

Open **`http://server-address/filemanager/`**. The first time, you create the administrator and choose the folder to manage (suggested: `/var/www`).

> **Why `chown`?** Filox works as the web server user (`www-data` on Debian/Ubuntu). To change files, that user must own them. On Debian `/var/www` belongs to root, so without this command Filox could only read.

### Fedora / Rocky Linux / AlmaLinux

```bash
sudo dnf install httpd php php-pecl-zip php-mbstring php-gd
sudo mkdir -p /var/www/html/filemanager
sudo cp index.php /var/www/html/filemanager/
sudo chown -R apache:apache /var/www
# SELinux: allow the web server to write to /var/www
sudo semanage fcontext -a -t httpd_sys_rw_content_t "/var/www(/.*)?"
sudo restorecon -R /var/www
sudo systemctl enable --now httpd
```

> On these distributions **SELinux** blocks writes by the web server even when permissions are correct: the `semanage` and `restorecon` commands are required.

### Arch Linux

Install `apache`, `php` and `php-apache` (or `php-fpm`), plus `php-gd` for thumbnails. In `/etc/php/php.ini` enable the lines `extension=zip` and `extension=gd`, copy the file as above and give the folder to the `http` user.

### openSUSE

```bash
sudo zypper install apache2 apache2-mod_php8 php8-zip php8-mbstring php8-fileinfo php8-posix php8-gd
```

Copy the file as above and give the folder to the `wwwrun` user.

### Nginx (with PHP-FPM)

In the site's `server` block:

```nginx
client_max_body_size 20m;   # upload chunks are up to 8 MB

location /filemanager/ {
    index index.php;
}
location ~ \.php$ {
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;   # adjust to your PHP version
}
```

### Restricting access to the local network (Apache)

```apache
<Directory /var/www/html/filemanager>
    Require ip 192.168.1.0/24
</Directory>
```

---

## Configuration

Personal preferences (language, theme, time zone, view, favorites…) are changed from the interface, in **Settings**. This section is about the general server settings.

On first start Filox creates the file **`fm-config.php`** next to `index.php` (permissions 600, not readable from the browser). The main entries can be edited by hand:

| Entry | Meaning | Default |
|---|---|---|
| `roots` | Authorized folders, each with a name: `['www' => '/var/www']`. With several folders, all of them appear in the tree. | the one chosen on first start |
| `allowed_ips` | Allowed IPs or networks, e.g. `['192.168.1.0/24', '10.8.0.0/24']`. Empty = everyone. | `[]` |
| `session_timeout` | Seconds of inactivity before signing out. | `1800` (30 min) |
| `max_login_attempts` | Wrong attempts before the lockout. | `5` |
| `lockout_minutes` | Length of the lockout. | `15` |
| `upload_max_mb` | Maximum size of an uploaded file (0 = no limit). | `0` |
| `upload_blocked_ext` | Extensions that cannot be uploaded, e.g. `['exe', 'sh']`. | `[]` |
| `editor_max_mb` | Maximum size of files opened in the editor. | `5` |
| `timezone` | Server time zone (used for automatic archive names and shown in Settings). File dates are shown in the time zone each user chooses. | `Europe/Rome` |

**Example with two folders and access from the LAN only:**

```php
'roots' => [
    'sites' => '/var/www',
    'data'  => '/srv/data',
],
'allowed_ips' => ['192.168.1.0/24'],
```

**Adding a read-only user:** create the password hash with

```bash
php -r 'echo password_hash("TheChosenPassword", PASSWORD_DEFAULT), PHP_EOL;'
```

and add it to `users`:

```php
'users' => [
    'admin'  => ['hash' => '...', 'readonly' => false, 'prefs' => [...]],
    'viewer' => ['hash' => '$2y$10$...', 'readonly' => true],
],
```

The `prefs` entry holds the user's personal preferences and is written by Filox when Settings are saved: you do not need to fill it in by hand.

---

## Updating and uninstalling

- **Updating:** replace `index.php` with the new version. Users, settings and preferences stay in `fm-config.php`.
- **Uninstalling:** delete the Filox folder (e.g. `/var/www/html/filemanager`). Your files are not touched.
- **Forgotten password:** delete `fm-config.php` and reload the page: the first-time setup starts again.

---

## FAQ

**I can't see the `filemanager` folder in the list.**
That is normal: Filox hides and protects its own folder, so you cannot delete it by mistake. On the server it is in `/var/www/html/filemanager`.

**I can't see files that start with a dot, like `.htaccess`.**
They are hidden in Settings: turn on "Hidden files". The status bar at the bottom shows how many items are hidden.

**I can't edit or upload files: "Insufficient permissions".**
The files belong to a different user than the web server's. On Debian/Ubuntu: `sudo chown -R www-data:www-data /var/www`. On Fedora/Rocky/Alma, check SELinux too (see [Installation](#installation)).

**On first start it says the folder is not writable.**
Filox must be able to save `fm-config.php` next to itself: `sudo chown www-data /var/www/html/filemanager`.

**The browser downloads the file or shows the code instead of the page.**
The web server is not running PHP. Check that the PHP module (or PHP-FPM) is installed and active, then restart the web server.

**I don't see photo thumbnails in the grid view.**
Install the `gd` extension (Debian/Ubuntu: `sudo apt install php-gd && sudo systemctl restart apache2`).

**File dates show the wrong time.**
Choose the correct time zone in Settings → Time zone. By default Filox uses the time zone of the computer you open it from.

**The interface is in Italian but I want it in English (or the other way round).**
Change it in Settings → Language, or with the links at the bottom of the sign-in page. With "Automatic", Filox uses Italian if it is the browser's first language, and English otherwise.

**The editor is black and white, without colors.**
The editor with syntax highlighting (Ace) is downloaded by the browser from `cdnjs.cloudflare.com`. If the computer you use Filox from has no internet access, the basic editor opens; it works and saves normally.

**Uploads stop with "chunk too large".**
Filox adjusts the chunk size to PHP's limits by itself, but the web server may have a lower limit. With Nginx, raise `client_max_body_size` (e.g. `20m`); with Apache, check that `LimitRequestBody`, if set, is not lower than 10 MB.

**"Copy path" doesn't copy anything.**
Some browsers only allow clipboard access over HTTPS. Filox uses a fallback that works almost everywhere; if it still fails, the full path is always visible in Properties.

**The session expires while I'm working in the editor.**
While the editor is open, Filox keeps the session alive. If it still expires (e.g. after a long break), copy any unsaved text before signing in again. The time is set with `session_timeout`.

**Can I use it on shared hosting?**
Yes, if the hosting offers PHP 8.1+ with the zip extension. It will work with the user and the limits that the hosting assigns to PHP.

---

## Support Filox

Filox is free and will stay free. If you find it useful and want to support its development, you can donate in the way you prefer:

- **GitHub Sponsors:** [github.com/sponsors/NunzioG72](https://github.com/sponsors/NunzioG72)
- **Ko-fi:** [ko-fi.com/nunziog72](https://ko-fi.com/nunziog72)
- **PayPal:** [paypal.me/NunzioG72](https://paypal.me/NunzioG72)

Every contribution helps me spend time on fixes and new features. You can also help without spending anything: star the project ⭐, report problems or ideas in [Issues](../../issues), and tell people who might need it.

---

## Author, license and credits

### Author and transparency

Filox File Manager was conceived, specified and tested by **Nunzio Grieco**. The code was written with the help of an artificial intelligence system (**Claude**, by Anthropic), based on the author's requirements, choices and checks.

Copyright © 2026 Nunzio Grieco — https://nunziogrieco.it

### License

Filox is **free software**, released under the **GNU General Public License version 3** or (at your option) any later version. You can use, study, modify and redistribute it free of charge, including in companies. If you distribute modified versions, they must also stay under GPL v3 and include their source code.

The program is provided **"as is", without any warranty**, not even the implied warranty of merchantability or fitness for a particular purpose. The full text is in the [LICENSE](LICENSE) file.

### Third-party components

- **Ace** (code editor) — https://ace.c9.io — Copyright © 2010 Ajax.org B.V., BSD license. It is not included in the Filox file: the browser loads it from cdnjs.cloudflare.com when the editor opens.

All other components (interface, icons, translations, logic) are part of Filox's `index.php` file.

### Reporting issues

Found a problem or have an idea? Open an issue in the project's **[Issues](../../issues)** section.
