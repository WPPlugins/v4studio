=== V4 Studio for Elementor ===
Contributors: webraders
Tags: elementor, design system, design tokens, typography, dynamic tags
Requires at least: 6.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Set your colors, fonts, spacing and brand details once in Elementor V4, then reuse them everywhere with ready-made global classes.

== Description ==

https://www.youtube.com/watch?v=6m1vt-kbVZA

Set your colors, fonts and spacing once, then reuse them across your Elementor V4 site. Apply a ready-made class to a button, card or heading. Change a shared color in V4 Studio, click **Add to Variables**, and every element using that color updates with it.

V4 Studio adds 146 variables and 699 global classes to Elementor. You manage your design values in V4 Studio and edit the classes in Elementor's class editor. It needs Elementor's Atomic Editor (V4) and works with the free version of Elementor.

**[Documentation](https://free.v4.studio/)** · **[Quick Start](https://free.v4.studio/docs/quick-start/)** · **[Free Wireframes](https://free.v4.studio/docs/free-wireframes/)**

== 📦 What you get ==

* **[Design Tokens](https://free.v4.studio/docs/tokens/)**: build a color palette from one color or an image, and set text sizes and spacing that scale smoothly from phone to desktop. Fonts, sizes, layout widths and corner radius are here too, all saved as Elementor variables.
* **[Ready-made classes](https://free.v4.studio/docs/classes/)**: 699 global classes for buttons, cards, text, layout and more. Edit them in Elementor's class editor. **Restore Shipped Classes** puts the originals back.
* **[Free wireframes](https://free.v4.studio/docs/free-wireframes/)**: ready-made sections on free.v4.studio, like [heroes](https://free.v4.studio/hero/), [features](https://free.v4.studio/features/), [pricing](https://free.v4.studio/pricing/) and [footers](https://free.v4.studio/footer/). Copy or download them, with no account. They are not inside the plugin, and a few contact sections use Elementor Pro's form.
* **[Brand Data](https://free.v4.studio/docs/brand-data/)**: save your company name, logos, contact details and social links once, and use them anywhere through Elementor's free dynamic tags. Connect your phone number to the header and the contact page, and changing that one field updates both. New sites start with made-up sample details and two sample logos in the Media Library.
* **[Import / Export](https://free.v4.studio/docs/import-export/)**: move your design tokens and Brand Data to another site in one JSON file.

== ✅ Safe saving ==

If a value is invalid, V4 Studio tells you which field to check and doesn't apply that save. When importing a file, it skips invalid values and lists them for review.

To restore one section, click **Reset** to preview its defaults, then **Add to Variables** to apply them. **Reset All to Defaults** asks for confirmation before saving.

== 🛟 Backup stylesheet ==

V4 Studio uses a backup stylesheet while it checks that your design system is available in Elementor, so your pages keep their styles in the meantime. If you see the notice "V4 Studio is using a backup stylesheet", select **Verify Now** to run the check again.

== 🌐 External Services ==

V4 Studio itself makes no requests to other hosts: not from its admin screens, not from the pages it outputs, and not from the server. Its font preview uses only fonts on your computer or stored on this site.

The default font tokens name Google Fonts families (Hanken Grotesk, DM Sans, Space Mono and Playfair Display). While Elementor's Google Fonts are on and its "Load Google Fonts Locally" setting is off, Elementor has visitors' browsers load these families from Google Fonts (https://fonts.google.com/), under Google's Terms of Service (https://policies.google.com/terms) and Privacy Policy (https://policies.google.com/privacy). To avoid that, choose other font tokens, turn on "Load Google Fonts Locally", or turn off Google Fonts in Elementor.

The V4 Studio screen and the Plugins screen link to free.v4.studio and v4.studio; the links open only when clicked.

== Installation ==

1. Install and activate Elementor. Its Atomic Editor (V4) must be on; it is on by default from Elementor 4.4.
2. Go to **Plugins › Add Plugin**, search for **V4 Studio**, select **Install Now**, then **Activate**.
3. As an administrator, open any admin page. V4 Studio adds its variables and classes to Elementor. Open **V4 Studio** in the WordPress menu to see them.

Guide with pictures: [Installation](https://free.v4.studio/docs/installation/).

== 🔒 Security ==

Only users who can manage the site's options (administrators) can use the V4 Studio screen, and every action checks that permission and a security token. A save from an out-of-date page is refused. Import text is limited to 10 MB and 64 levels of nesting.

== 💻 Source ==

All of V4 Studio's code ships readable in this plugin. The generated `defaults/class-history.json` is built from the CSS files in `defaults/`.

== 📜 License and trademarks ==

Copyright © 2026 Webraders. V4 Studio for Elementor, including its bundled images, is distributed under the GPLv2 or later license. The V4 Studio name and logo are trademarks of Webraders.

== Frequently Asked Questions ==

= Do I need Elementor Pro? =

No. You can use V4 Studio's design tokens, ready-made classes and Brand Data with the free version of Elementor. You'll need Pro to edit a class's **Custom CSS** in Elementor, or to use a wireframe section that includes an Elementor Pro form.

= Will V4 Studio change pages I've already built? =

V4 Studio adds design variables and global classes to Elementor. It doesn't automatically apply them to your existing elements. Once you use a V4 Studio class or variable on a page, changes to that shared style carry through wherever you've used it.

= Where can I find the free wireframes? =

Open the [Free Wireframes library](https://free.v4.studio/docs/free-wireframes/), choose a page or section, and click **Copy**. In the Elementor editor, right-click the canvas and choose **Paste from other site**. You can browse and copy wireframes without an account.

= Why don't I see the V4 Studio classes after activation? =

Open **V4 Studio** in your WordPress dashboard as an administrator. V4 Studio adds its classes and variables the first time an administrator opens a dashboard page after activation. If you see the notice "V4 Studio needs Elementor's Atomic Editor (Editor V4)", click **Turn On the Atomic Editor** to open Elementor's settings and turn it on.

= Why does Elementor show var() instead of a size? =

`var(...)` means the element gets its size from a shared design variable. For example, two cards can use the same spacing variable for their padding. Change that variable once, and both cards update.

= Where do I add my own CSS? =

In a class's Custom CSS section in Elementor's class editor. That section needs Elementor Pro.

= What does V4 Studio save, and what happens if I uninstall it? =

Your settings, including Brand Data and your design tokens, are saved in your WordPress database. If you delete V4 Studio with WordPress's Delete action, its settings are removed, on every site of a network. The variables and classes it added to Elementor stay, so your pages keep their styles, and the two sample logos stay in your Media Library. V4 Studio also keeps a small record of the Elementor variables it created, so a reinstall recognizes them. Deleting the plugin files by hand does not run this clean-up.

= Where can I find more help? =

See the [documentation](https://free.v4.studio/) and [Troubleshooting](https://free.v4.studio/docs/troubleshooting/), or ask in this plugin's support forum.

== Screenshots ==

1. Color Palette, built from one color and a harmony.
2. Type Scale: fluid text sizes, previewed on desktop, tablet and phone.
3. Fonts: heading, body, accent and quote fonts.
4. Fluid Spacing: values for phones and large screens. Fluid Size and Fluid Radius work the same way.
5. Aliases: names for a job that point to another value.
6. Brand Data: company details and links for Elementor dynamic tags.
7. Import / Export: move design tokens and Brand Data in one JSON file.
8. Free Wireframes on free.v4.studio: copy or download ready-made sections, no account needed. Not inside the plugin.
9. Documentation on free.v4.studio: live previews of the bundled classes.

== Changelog ==

= 1.1.4 - 2026-12-06 =

Tested with Elementor and Elementor Pro 4.4.2.

* **New classes for Elementor's newer widgets:** Tabs (`tabs-menu-base`, `tab-base`, `tab-compact`, `tab-inverse`), Carousel pagination (`carousel-pagination-base`, `carousel-dot-base`, `carousel-dot-inverse`), icon buttons for carousel arrows and video play/pause (`button-icon`, `button-icon-compact`, `button-icon-overlay`), and form messages (`form-message-success`, `form-message-error`). Carousel and Form are Elementor Pro widgets; the classes do nothing without them.
* **Setting rows:** a link or button inside a setting row opens or works again. Before, clicking it only moved the focus to the row's dropdown.
* **Reset All to Defaults** has the red outline of the other actions that replace your settings.
* **Design Tokens:** each section opens with a chevron, like the other section lists, in a slightly shorter row.
* **Import / Export:** Import Selected is shown from the start, greyed out until you choose a file, and both buttons sit inside their boxes.
* **Color picker:** screen readers now hear each slider's name (Hue, Saturation, Lightness, Alpha) without the number in it, and Alpha as a percentage.

== Upgrade Notice ==

= 1.1.4 =

Adds classes for Elementor's Tabs, Carousel, icon buttons and form messages, and fixes links inside setting rows.
