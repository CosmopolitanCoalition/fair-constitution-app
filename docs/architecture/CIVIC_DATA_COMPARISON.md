# Civic data of the Coalition site compared with the node (W-1052)

Last changed: 2026-12-22.

The Coalition site has a custom plugin, "Civic Data Scraper". This page compares it with the node:
what the plugin gives a visitor, what the node gives, and what is missing. It changes no map data.
Any change to map data waits for the word of the operator.

## 1. What is known about the plugin

| Source | What it says |
|---|---|
| Desk read of the plugin folder, 2026-12-19 (Work row W-1052) | One file, about 970 lines. It loads United States zip code areas from a file. It reads representatives from a civic information service. It stores both in three tables. |
| Public pages of the site, read 2026-12-22 | The menu links to no lookup page. The site search for "zip code", "civic data" and "your representatives" returns no lookup page. The public interface list of the site (`/wp-json/`) names no interface of this plugin. |

Not known: the code was not read for this page. A search does not show a short code inside a page
layout, or a page for members only. So this page does not say that no visitor can reach the lookup.
It says that none was found from outside. The names of the three tables and of the civic
information service are also not known here.

## 2. The comparison

| Function | Plugin | Node | Missing on the node |
|---|---|---|---|
| Areas | Zip code areas of the United States | The places of the whole planet with their boundaries, from the smallest loaded place up to the planet. Each place has a page and a map: `/jurisdictions`, `/jurisdictions/<place>`, `/jurisdictions/<place>/map`. | Zip code areas. A zip code area is a mail delivery area. It is not a place with a government, and it can cross a county line. |
| Find a place | By zip code | By a point on the map or from the device, and by a typed place name (`app/Services/FirstStart/PlaceChain.php`). With an address service connected by the owner, a typed address also works, and what is found depends on that service (`app/Services/Integrations/AddressLookup.php`). | A lookup by zip code that needs no outside service. |
| Who represents me | The present real officeholders, from a civic information service | The members that people elected in the chambers of the node, for the person's own district (`app/Services/RepresentativesResolver.php`). On the page `/civic/record?tab=representatives` and by voice ("who represents me", `app/Services/Assistant/Community/MyRepresentatives.php`). | The officeholders of today's real governments. The node holds none. |
| Who can ask | Not known (see section 1) | A signed-in person with a confirmed place, for their own representatives. Everyone can read the pages of the places and chambers. | A lookup for a guest who types a place and sees its representatives in one step. |
| Coverage | United States | The planet | Nothing |
| Freshness | As old as the last load | The node's own record, current at each read | Nothing |

## 3. What this means

1. The two answer different questions. The plugin names who holds office in a real government
   today. The node names who holds a seat in a community on the node. A page that shows both must
   name the source of each, so that nobody reads one as the other.
2. The node replaces the area part of the plugin with its own places, except the zip code.
3. The node does not replace the list of real officeholders.

## 4. Choices of the operator

None of these is built. Each one waits for his word.

| Choice | What it needs | Touches map data |
|---|---|---|
| A. Leave both out. The site links to the place pages of the node. | Nothing | No |
| B. Add a zip code lookup: a list that gives, for each zip code, one middle point. The point then finds the place as it does today. | One public list for each country, loaded as a table of its own | No. No boundary is added or changed. |
| C. Add zip code areas as shapes. | A new layer beside the places | Yes |
| D. Show the officeholders of real governments beside the chamber of the node, with the source named. | An outside service or a public list, and a rule for how old it may be | No |

The choice between them belongs to the operator. A and B change no boundary.
