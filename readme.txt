=== Concession Inventory ===
Requires at least: 6.3
Requires PHP: 7.4
Stable tag: 0.5.1
License: GPL-2.0-or-later

Simple inventory for the concession stand: count on a phone after each game, enter deliveries, and see what to reorder.

== Getting started ==

1. In WordPress, open Inventory > Settings. If the site also runs the Concession Menu Board plugin, Square is already connected. Otherwise paste a Square access token (it needs ITEMS_READ, MERCHANT_PROFILE_READ and ORDERS_READ).
2. Check "Count sales from", then save. To get an email when something is low, tick the box under "Low-stock email" too.
3. Open Inventory > Items. "Add from Square" adds drinks, candy and other things you sell just as you buy them. "Add item" adds supplies and ingredients.
4. Edit each item to set how many come in a case and when it is low.
5. Open Inventory on your phone and do a first count. From then on, sales lower the expected amounts.

The page is at your-site/concession-inventory/. It needs a login: Administrators, and the "Concessions Lead" role.

== After a game ==

Open Count, type what is there in cases, singles or both, and tap Save count. Leave an item empty to skip it. After saving, each line shows the gap between what you counted and what was expected. "Short" means given away, wasted or not rung up.

If anything is at or below its low level, one email goes out with the list. The Reorder tab shows the same list.

== Deliveries ==

Open Received, type what came in, and tap Add to stock. Enter deliveries before you count.

== Items that go down with sales ==

In an item, "Goes down when these sell in Square" lists the products that use it up and how many each sale uses. Food trays can go down with nachos, and Airheads sold 3 for $1 use 3 per sale. Things like oil, kernels and cheese can be left untied and just counted.

== Moving sections and items ==

Under Inventory > Items, drag the dots next to a section or an item. It saves by itself, and every page follows the same order.

== Mistakes ==

Open History, tap the count or delivery, and tap Undo. Removed items can be brought back under Inventory > Items > Removed items.

Square is only read. Nothing is ever changed there.

== Concession Inventory (0.1.0) ==

First version: items, after-game count, deliveries, Square sales, reorder list and low-stock email.

== Concession Inventory (0.1.1) ==

The Stock list shows the total in large type, with the cases in small grey type below it.

== Concession Inventory (0.1.2) ==

The total also comes first on Count, Received, Reorder, History and in the low-stock email, like "116 (2 cases + 20)".

== Concession Inventory (0.1.3) ==

The menu at the bottom of the page now has icons and a dark green background, so it is easier to spot.

== Concession Inventory (0.2.0) ==

Move sections: put drinks, candy or anything else you count often at the top. Stock, Count, Received, Reorder, saved counts and the low-stock email all follow that order.

== Concession Inventory (0.2.1) ==

The "Sold in Square but not lowering any item" list is gone from the Stock page.

== Concession Inventory (0.3.0) ==

Items are now added, edited and removed in WordPress under Inventory > Items. Sections, and items inside a section, are put in order there too by dragging them. The phone page is just for stock, counting, deliveries and reordering.

== Concession Inventory (0.3.1) ==

Empty "Counted by" fields were set to "each".

== Concession Inventory (0.3.2) ==

Undoes 0.3.1: "Counted by" is empty again for single pieces.

== Concession Inventory (0.3.3) ==

The line under each item name on Stock, Count and Received now shows the case size, like "24 per case". The box next to Cases is named after "Counted by", like "Bags". The gap from what was expected shows after you save the count, not while you type.

== Concession Inventory (0.4.0) ==

The page has the same ☰ menu at the top left as the menu board, sales tally and volunteer check-in pages, and those pages link here.

The concessions head and assistant can now use this page: give their logins the new "Concessions Lead" role under Users. They can see stock, count, enter deliveries and see the reorder list and history. Items and settings stay with Administrators.

The menu and the role need Concession Menu Board 0.12.0 or newer.

== Concession Inventory (0.4.1) ==

The Settings link is gone from the top of the phone page. Settings are in WordPress under Inventory > Settings.

== Concession Inventory (0.4.2) ==

Low-stock emails are off. To turn them on, go to Inventory > Settings, tick the box under "Low-stock email" and save. The Reorder page works the same either way.

== Concession Inventory (0.5.0) ==

Reorder page: tap "Email this list to me" to get the list at the email address on your own login. It works even when the automatic low-stock emails are off. The link to WordPress on that page is gone.

== Concession Inventory (0.5.1) ==

When you add or edit an item, the form names what you count it by: "uses 0.1 bag per sale" instead of "uses 0.1 per sale". The low level and starting amount say "bags" instead of "singles" too.
