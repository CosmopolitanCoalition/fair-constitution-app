# Institution breakpoints

Last changed: 2026-12-19. Rubric answer `box-settings-constitutional`. Work rows W-1011 to W-1017.

This document states the population at which a place needs each institution. It gives the
sources, states where the evidence is thin, and proposes the first numbers. The numbers are
amendable constitutional settings. The code is the authority on what is built:
`app/Services/Institutions/InstitutionBreakpoints.php`.

## The rule

- A place with one confirmed resident has its first body, a council.
- Each further institution opens when the count of confirmed residents of the place reaches
  its breakpoint.
- A legislature can create an institution earlier by an act. The breakpoint is the latest
  moment, not the earliest.
- Nothing closes when the population falls. See "When the population falls".

The count is the count of confirmed residents on the node (active residency confirmations).
It is not the map population. The sources below count all inhabitants of real places. A
node holds a part of the inhabitants of a place. A legislature that finds the defaults too
high for its node lowers them by an act.

## Proposed first numbers

| Institution | Setting | Default | Lowest | Highest | Form below the number |
|---|---|---|---|---|---|
| Council (first body) | none | 1 | | | No body. A place with no resident has no institution. |
| Standing committees | `breakpoint_committees` | 3,500 | 1 | 1,000,000 | The council works as one body. |
| Separate executive | `breakpoint_executive` | 5,000 | 1 | 1,000,000 | The council holds the executive function. |
| Court | `breakpoint_court` | 5,000 | 1 | 1,000,000 | The court of the nearest parent place hears the cases. |
| Departments | `breakpoint_departments` | 8,000 | 1 | 1,000,000 | The council and the executive do the work themselves. |
| Election board of its own | `breakpoint_election_board` | 20,000 | 1 | 1,000,000 | The first board (the system) runs the elections. |
| Second chamber | not built | 20,000 proposed | | | See "Conflict with the seat law". |

The smallest election board is a separate setting, `election_board_min_members`. Default 3,
lowest 3, highest 99.

A council of a very small place holds no more members than the place has people. A place of
3 people has a council of 3. The cube-root law gives 5 members at 150 people, which is the
smallest council in English law.

## Sources

Each link was opened and the fact was read on the page on 2026-12-19, unless the row says
"not confirmed".

### Council only

| Fact | Number | Source |
|---|---|---|
| England: a parish of 150 electors or fewer has a parish meeting and no council | 150 | [Local Government and Public Involvement in Health Act 2007, s.94(3)](https://www.legislation.gov.uk/ukpga/2007/28/section/94) |
| England: a council is mandatory from 1,000 electors | 1,000 | [the same section, s.94(2)](https://www.legislation.gov.uk/ukpga/2007/28/section/94) |
| England: the smallest parish council has 5 members | 5 members | [Wikipedia, Parish councils in England](https://en.wikipedia.org/wiki/Parish_councils_in_England) |
| Schleswig-Holstein: an assembly of all citizens up to 70 inhabitants | 70 | [de.wikipedia, Gemeindeversammlung](https://de.wikipedia.org/wiki/Gemeindeversammlung) |
| Switzerland: a parliament replaces the assembly usually above 10,000 | 10,000 | [de.wikipedia, Gemeindeversammlung](https://de.wikipedia.org/wiki/Gemeindeversammlung) |
| Massachusetts: open town meeting below 6,000; a representative meeting is allowed from 6,000 | 6,000 | [Massachusetts Municipal Association](https://www.mma.org/local-government-101/) |
| France: 7 council members below 100 inhabitants, 11 below 500 | 7 members | [fr.wikipedia, Conseil municipal](https://fr.wikipedia.org/wiki/Conseil_municipal_(France)) |
| Spain: open council for very small municipalities | under 100 | [Ley 7/1985, art. 29](https://www.boe.es/buscar/act.php?id=BOE-A-1985-5392) |
| Spain: 3 councillors up to 100 residents, 5 up to 250 | not confirmed | [LOREG art. 179](https://www.boe.es/buscar/act.php?id=BOE-A-1985-11672) |
| Face-to-face groups hold to about 150 people | 150 | [Dunbar's number](https://en.wikipedia.org/wiki/Dunbar%27s_number) (Dunbar 1992, DOI 10.1016/0047-2484(92)90081-J) |
| The size of an assembly follows the cube root of the population | | [Cube root law](https://en.wikipedia.org/wiki/Cube_root_law) (Taagepera 1972, DOI 10.1016/0049-089X(72)90084-1) |

### Separate executive

| Fact | Number | Source |
|---|---|---|
| Spain: an executive board (Junta de Gobierno Local) is mandatory above 5,000 inhabitants | 5,000 | [Ley 7/1985, art. 20.1](https://www.boe.es/buscar/act.php?id=BOE-A-1985-5392) |
| United States: the council-manager form is 38% of cities of 2,500 to 4,999, 47% of 5,000 to 9,999, 53% of 10,000 to 24,999 | 5,000 | [ICMA Municipal Yearbook 2012](https://icma.org/sites/default/files/303819_Form%20of%20Government%20Statistics%20-%20Cities%20%282012%29%20-%20Council-Manager%20versus%20Mayor-Council%20%28Specific%20Population%20Ranges%29.pdf) |
| Massachusetts: the city form needs 12,000 residents; below that the select board is the executive | 12,000 | [Massachusetts Municipal Association](https://www.mma.org/local-government-101/) |
| France: at most 2 deputies in a council of 7 | | [fr.wikipedia, Adjoint au maire](https://fr.wikipedia.org/wiki/Adjoint_au_maire) |

### Court

| Fact | Number | Source |
|---|---|---|
| Montana: a city of 4,000 or more may have a municipal court | 4,000 | [MCA 3-6-101 (2009 text)](https://mca.legmt.gov/bills/2009/mca/3/6/3-6-101.htm) |
| North Dakota: a city under 5,000 may abolish its court; the judge is a lawyer from 5,000 | 5,000 | [North Dakota Courts](https://www.ndcourts.gov/other-courts/municipal-courts) |
| Spain: a lay judge of the peace where no first-instance court sits | | [es.wikipedia, Juzgado de paz](https://es.wikipedia.org/wiki/Juzgado_de_paz) |
| Sark: about 500 people, one lay judge | 500 | [Seneschal of Sark](https://en.wikipedia.org/wiki/Seneschal_of_Sark) |
| Pitcairn: 35 people, the council is also the court | 35 | [Pitcairn Islands](https://en.wikipedia.org/wiki/Pitcairn_Islands) |
| Tuvalu: an island court on each island | | [Judiciary of Tuvalu](https://en.wikipedia.org/wiki/Judiciary_of_Tuvalu) |

### Departments

| Fact | Number | Source |
|---|---|---|
| Schleswig-Holstein: a joint administration (Amt) serves as a rule 8,000 inhabitants or more | 8,000 | [de.wikipedia, Amt (Kommunalrecht)](https://de.wikipedia.org/wiki/Amt_(Kommunalrecht)) |
| Bavaria: small municipalities share one administration | | [de.wikipedia, Verwaltungsgemeinschaft (Bayern)](https://de.wikipedia.org/wiki/Verwaltungsgemeinschaft_(Bayern)) |
| England: one paid clerk does the administration of a parish | | [Wikipedia, Parish councils in England](https://en.wikipedia.org/wiki/Parish_councils_in_England) |

### Committees

| Fact | Number | Source |
|---|---|---|
| Spain: every municipality has one accounts committee | any size | [Ley 7/1985, art. 20.1](https://www.boe.es/buscar/act.php?id=BOE-A-1985-5392) |
| England: a parish council may form committees at any size | any size | [Wikipedia, Parish councils in England](https://en.wikipedia.org/wiki/Parish_councils_in_England) |

### Election board

| Fact | Number | Source |
|---|---|---|
| Nebraska: an election commissioner is optional for counties of 20,000 to 100,000 | 20,000 | [Neb. Rev. Stat. 32-211](https://nebraskalegislature.gov/laws/statutes.php?statute=32-211) |
| England: an officer of the district council runs a parish election | | [Representation of the People Act 1983, s.35](https://www.legislation.gov.uk/ukpga/1983/2/section/35) |

### Second chamber

| Fact | Number | Source |
|---|---|---|
| Palau, the smallest polity with two chambers that was found | 21,186 | [List of legislatures by number of members](https://en.wikipedia.org/wiki/List_of_legislatures_by_number_of_members) |
| Northern Mariana Islands 51,483; American Samoa 54,517; Bermuda 69,839; Isle of Man 86,866 | 50,000 and more | [the same list](https://en.wikipedia.org/wiki/List_of_legislatures_by_number_of_members) |
| About one fourth of small states have two chambers | | [Anckar 2018, Small States and Territories 1(1)](https://um.edu.mt/library/oar/handle/123456789/44442) |
| Everett, Massachusetts (49,075) was the last city of the United States with two chambers | 49,075 | [Everett, Massachusetts](https://en.wikipedia.org/wiki/Everett,_Massachusetts) |

## Where the evidence is thin

- Committees. No source ties standing committees to a population. The number 3,500 is a desk
  judgement: the cube-root council has about 15 members at that size.
- Departments. One firm number only (8,000, Schleswig-Holstein). No staffing figures by
  population band were confirmed.
- Election board. The confirmed thresholds are for counties. No source for small communities.
- Court. The small-state examples are from Wikipedia, not from primary law.
- Spain. The scale of 3 and 5 councillors was not confirmed on the legal text.
- France. The figures are from fr.wikipedia, not from Légifrance.
- Second chamber. The comparative studies (Lijphart, Massicotte, IPU Parline) were not opened.

## What opens, and how

`InstitutionOpenings::evaluate()` runs when a residency is confirmed and at each sweep of the
clock. One opening is one row in `institution_openings`, one entry in the audit chain
(`institution.opened`, with the population, the setting and its value), one public record
and one notice to each resident.

| Institution | What the opening does |
|---|---|
| Council | The existing start: a legislature, the first election board, the first general election. |
| Committees | The standing committees are created as system acts, to the committee target of the chamber. |
| Executive | The executive becomes a delegated committee. Its members are selected from the serving members of the legislature in the same manner as committees. |
| Court | The court gets its bench of vacant seats. Nomination and confirmation follow the usual path. |
| Departments | The mandatory departments are chartered as system acts. |
| Election board | The opening is recorded and announced, with the smallest number of members as open seats. The legislature names the members by its act (F-LEG-012). The system does not pick persons. The board takes over when it holds the smallest number of members. |

## When the population falls

Rule: an institution that is open stays open. The count is read only to open, never to close.

Reasons:

1. An open institution holds people in office with terms, cases in progress and records. To
   close it by a count would end terms and cases without an act.
2. The count moves both ways near a breakpoint. A rule that closes would open and close the
   same institution again and again.
3. A legislature can dissolve an institution by an act (for a court, form F-LEG-044). The
   decision to close is a decision of the people of the place, not of a counter.

## Conflict with the seat law

Reported, not resolved.

1. Second chamber. In the code a place has a second chamber (Type B) when it has child
   places. Population is not read (CLAUDE.md, Bicameral Support; `ActivationService::seatPlan`).
   A population breakpoint for the second chamber changes the seat law. No setting was added.
2. Size of the first council. The chamber sizes from the map population of the place (the
   cube-root law over its own row), not from the count of confirmed residents. A place with
   a map population of 50,000 and one confirmed resident has a chamber of 37 seats and one
   person to fill them. The ruling of 2026-09-20 (no more members than distinct people)
   applies when seats are filled. The chamber size was not changed.
