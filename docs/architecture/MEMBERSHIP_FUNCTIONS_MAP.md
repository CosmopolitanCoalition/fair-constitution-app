# Membership functions: Paid Memberships Pro to the node (W-1045)

Last changed: 2026-12-20.

This table maps each membership function of the WordPress plugin Paid Memberships Pro to the
node. "Built" names the code that does it. "Partly" names the code and what is missing. "Not
built" names what is missing. A missing function needs a new row in the Work list. The desk adds
rows; this table does not.

| Function | Node | Where |
|---|---|---|
| Levels | Built. An organization keeps up to 40 named levels. An active membership carries its level. | `app/Services/Organizations/OrgMemberLevels.php:64` (list), `:75` (add); `database/migrations/2027_01_24_200300_org_member_levels_and_offers.php` |
| Dues | Built, one policy per organization. A member pays dues as an ordinary transfer of kind `dues`. There is no dues engine and no schedule. | `app/Http/Controllers/Organizations/OrgEconomyController.php:148` (pay), `:203` (policy); `app/Domain/Forms/Handlers/FundsTransfer.php:83` |
| Approval | Built. A person applies; the agent or a person with the membership task accepts or declines. | `app/Services/Organizations/OrgMembershipService.php:39` (apply), `:90` (accept); `app/Domain/Organizations/StaffTask.php:22` |
| Invite only | Built. An officer makes an invite link; the link files a request, it never makes a member. An imported list makes offers. | `app/Services/Invites/OrganizationInvites.php:54`; `app/Services/Organizations/OrgMemberLevels.php:187` (offers), `:202` (accept) |
| Group accounts | Partly. A household is an organization type with its own members. One person cannot pay or hold seats for a group. | `app/Services/Household/HomeHousehold.php:25`. Not built: one payer with seats for others. |
| Member directory | Built for people inside the organization: the members list of an organization. | `app/Services/Bodies/BodyHome.php:84` |
| Member homepages | Built. Each person has a profile card and may keep a personal site. | `app/Services/ProfileCard/ProfileCard.php:31`; `app/Services/Sites/Sites.php:101` (owner type user) |
| Membership card | Not built. No printable or phone card shows a membership and its level. | |
| Badges | Partly. Awards exist for a person. No award comes from a membership level. | `app/Services/AchievementService.php:53`. Not built: a badge per level. |
| Roles | Built. Membership kinds member, shareholder and partner; officer tasks by grant. | `app/Models/OrgMembership.php:19`; `app/Domain/Organizations/StaffTask.php:22` |
| Lock level | Not built. Nothing stops a member from leaving or from a level change. | |
| Level cost text | Not built. Dues are one amount per organization, not a text per level. | `app/Http/Controllers/Organizations/OrgEconomyController.php:203` (the one policy) |
| Local or variable pricing | Built (W-1104). A level has a fixed price or an amount the member chooses from a lowest amount up, and a price of its own for a place. The price of the smallest place a member lives in counts. A member pays after the organization accepts them, at the organization's own provider. | `app/Services/Organizations/OrgDues.php` (`prices`, `pay`, `paid`); `app/Services/Payments/PaymentButtons.php` (`saveLevelPrice`) |
| Email confirmation | Built. A new address is confirmed by a link before it counts. | `app/Services/NodeMail/AddressConfirmation.php:20` |
| Strong passwords | Built. The register and reset forms use the password rule of the box. | `app/Http/Controllers/Auth/RegisteredUserController.php:75` |
| Import members from CSV | Built. The members export of Paid Memberships Pro (columns `email` and `membership`) imports as offers; a person becomes a member only by accepting. Command and page. | `app/Services/Organizations/OrgMemberLevels.php:91`; `app/Console/Commands/OrgImportMembersCommand.php:21`; `resources/js/Pages/Organizations/Mine.vue` |
| Navigation menus by level | Built. The site menu shows a page for members only to those members. | `app/Services/Sites/SitePublic.php:80` |
| Pages by level | Built. A site page is for everyone, for every member, or for the members of one level. | `app/Services/Sites/SitePublic.php:86`; `app/Services/Sites/Sites.php:265` |
| Reports | Partly. The members list counts members. No report of joins, leaves or dues over time. | `app/Services/Bodies/BodyHome.php:84`. Not built: membership reports over time. |
| Affiliates | Built (W-1105) without a reward. An officer switches on a link for each member; a person who joins by it counts once for that member, and the count shows who paid dues. | `app/Services/Organizations/OrgReferrals.php`; `app/Services/Invites/OrganizationInvites.php` (`createForMember`) |
| Reason on leaving | Partly. A membership ends with a reason from a closed list (resigned, removed, transferred, dissolved). No free text from the member. | `app/Services/Organizations/OrgMembershipService.php:126`; `app/Models/OrgMembership.php:34` |

## Not built (each needs a new row in the Work list)

1. Group accounts: one payer with seats for others.
2. Membership card.
3. Badges per level.
4. Lock level.
5. Level cost text.
6. Membership reports over time.
7. Reason on leaving, in the member's own words.
