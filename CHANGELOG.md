# CHANGELOG

## 1.1.2

-   Fixed: a Twig template with an example of PHP code (`<?php` without `?>`) lost the links between its tags and the
    e-mail: the rest of the file was taken for PHP

## 1.1.1

-   Fixed: the highlight of a line of code ended at the edge of the panel when the code was scrolled sideways

## 1.1.0

-   The code of the template is in the panel, next to the e-mail: point at a tag to see what it has made, or at an
    element to see its tag. Loops, conditions and your own components too
-   The HTML is in the panel too, and a line of it shows its element. The code scrolls only when nothing of the tag is
    on the screen, and slowly
-   The look of the site of Letterpress: its colors and fonts, light and dark; the e-mail and its code are two sheets
-   The names without "Email" at the end: `WelcomeEmail` is Welcome
-   Fixed: the edge of the panel cut the tooltips
-   The panel is on the right of a wide window until you move it

## 1.0.2

-   A new logo: an e-mail put together from blocks

## 1.0.1

-   The Inbox view shows the text of `<Preview>` again: it said "No `<Preview>`" for every e-mail

## 1.0.0

-   The package: the preview and `letterpress:export`, before in `typefoundry/letterpress-dev-bundle`
