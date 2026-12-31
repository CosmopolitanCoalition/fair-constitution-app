<template>
    <Head :title="t('c_jurisdictions.show.head_title', 'Jurisdiction map')" />
    <!-- FULL-BLEED TOOL SURFACE (operator, 2026-08-04, with the district mapper
         as the stated reference: "it takes up the whole screen and it has the
         map up in the side").

         This was a PageScaffold under `variant: 'wide'` — a SCROLLING document
         shell. Two consequences, both visible in the operator's screenshot:
         wide caps content at 96rem, which is the dead space down each side; and
         it gives the map no viewport column to fill, so the previous author
         pinned the height with `calc(100vh - 22rem)` — a GUESS at how tall the
         chrome above the map would be. Whenever the real chrome exceeds the
         guess (guest banner + h1 + intro + About panel: exactly what was on
         screen) the Leaflet pane overflows the viewport and covers the nav's
         Learn and Demo tabs. That is the bleed.

         `variant: 'flush'` is the contract this surface was always meant to
         use — components.css names it outright: "Full-bleed tool surfaces
         (Leaflet viewers, district mapper, jurisdiction table)". It zeroes the
         max-width and padding, pins the shell to 100vh, and hands this element
         the exact screen remainder. The height is MEASURED, so no magic number
         can drift out of date again.

         PageScaffold goes with it. It rendered the <h1>, the intro prose and
         the collapsed "About this surface" panel — all moved to the Learn tab
         per the operator, and all of it duplicating the sidebar, which already
         carries the name, breadcrumb, population and member count. The district
         mapper has no scaffold either. -->
    <div class="jurisdiction-explorer" :class="{ 'jurisdiction-explorer--details': mobileDetails }" @keydown.esc="closeDetails">
            <div class="jurisdiction-mobile-toolbar">
                <h1>{{ jurisdiction.name }}</h1>
                <button ref="detailsToggle" type="button" class="btn btn--secondary"
                        :aria-expanded="mobileDetails" aria-controls="jurisdiction-details"
                        @click="mobileDetails = !mobileDetails">
                    {{ mobileDetails ? t('c_jurisdictions.show.back_to_map', 'Back to map') : t('c_jurisdictions.show.mobile_details', 'Details') }}
                </button>
            </div>

            <!-- Left panel: metadata -->
            <aside id="jurisdiction-details" class="jurisdiction-details bg-gray-900 border-e border-gray-800 flex flex-col overflow-y-auto"
                   :aria-label="t('c_jurisdictions.show.details_label', 'Jurisdiction details')">

                <!-- Breadcrumb. Every entry — including the first (planet
                     root) — links to that jurisdiction's own map page via
                     its slug. Previously the first entry hardcoded
                     `/jurisdictions` (the table-list index), which made
                     clicking "Earth" leave the map view entirely. -->
                <div class="px-4 py-3 border-b border-gray-800 text-xs text-gray-400 flex flex-wrap gap-1 items-center">
                    <template v-if="ancestors.length > 0">
                        <a :href="`/jurisdictions/${ancestors[0].slug}/map`" class="text-blue-200 hover:text-white transition-colors">
                            {{ ancestors[0].name }}
                        </a>
                        <template v-for="ancestor in ancestors.slice(1)" :key="ancestor.id">
                            <span class="text-gray-300">›</span>
                            <a :href="`/jurisdictions/${ancestor.slug}/map`" class="text-blue-200 hover:text-white transition-colors">
                                {{ ancestor.name }}
                            </a>
                        </template>
                    </template>
                    <template v-else>
                        <!-- On Earth itself: "World" is the implicit root,
                             no clickable parent above. Render as plain text. -->
                        <span class="text-gray-300">{{ t('c_jurisdictions.show.breadcrumb_world', 'World') }}</span>
                    </template>
                    <span class="text-gray-300">›</span>
                    <span class="text-gray-200">{{ jurisdiction.name }}</span>
                </div>

                <!-- Main info — compact header (District Mapper pattern):
                     name + adm-label + inline population/members in one block,
                     no separate stat cards. Frees vertical space for the
                     review-issues panel and the map-data-review overlay. -->
                <div class="p-4 flex flex-col gap-4">
                    <div>
                        <span class="inline-block text-xs font-medium px-2 py-0.5 rounded-full bg-blue-900 text-blue-300 mb-2">
                            {{ jurisdiction.adm_label }}
                        </span>
                        <h1 class="text-xl font-bold text-white leading-tight">{{ jurisdiction.name }}</h1>
                        <p v-if="jurisdiction.iso_code" class="text-sm text-gray-400 mt-0.5">{{ jurisdiction.iso_code }}</p>

                        <!-- Inline stats line. Colors match the map-control
                             toggle buttons and pull from the Wong colorblind-
                             safe palette (the same set the District Mapper
                             uses): #E69F00 orange = Population,
                             #56B4E9 sky-blue = Members. -->
                        <div class="flex flex-wrap items-baseline gap-4 mt-3">
                            <div>
                                <span class="text-lg font-semibold tabular-nums" style="color: var(--wong-orange)">{{ formatPop(jurisdiction.population) }}</span>
                                <span class="text-xs text-gray-300 ms-1">{{ t('c_jurisdictions.show.stat_population', 'population') }}</span>
                                <span v-if="jurisdiction.population_year" class="text-[10px] text-gray-300 ms-1">
                                    ({{ jurisdiction.population_year }})
                                </span>
                            </div>
                            <div>
                                <span class="text-lg font-semibold tabular-nums" style="color: var(--wong-skyblue)">{{ localeFmt.number(childCount) }}</span>
                                <span class="text-xs text-gray-300 ms-1">{{ t('c_jurisdictions.show.stat_places_within', 'places within') }}</span>
                            </div>
                        </div>
                    </div>

                    <Link :href="`/jurisdictions/${jurisdiction.slug}`"
                          class="block w-full text-center text-sm font-medium px-3 py-2 rounded bg-blue-700 hover:bg-blue-600 text-white transition-colors">
                        {{ t('c_jurisdictions.show.overview_link', 'Jurisdiction overview →') }}
                    </Link>

                    <!-- Primary legislature entry (operator 2026-09-05): "View
                         Legislature" directly under the name, defaulting to the
                         Districts map. The bottom institution-nav card keeps the
                         Chamber / Create-first-map / Election / Executive / Judiciary
                         links. -->
                    <a v-if="legislature_id && has_district_map"
                       :href="`/legislatures/${jurisdiction.slug}/districts`"
                       class="block w-full text-center text-xs font-medium px-3 py-2 rounded
                              bg-emerald-800 hover:bg-emerald-700 text-emerald-100 transition-colors">
                        {{ t('c_jurisdictions.show.legislative_maps_link', 'Legislative maps →') }}
                    </a>

                    <!-- P.6 — Review-issue badges. Lights up when this row
                         shows up in any DataReviewService category so the
                         operator can audit specific jurisdictions during
                         the acceptance pass. -->
                    <div v-if="setupToolsVisible && hasAnyReviewBadge" class="bg-gray-800 rounded-lg p-3 space-y-1.5">
                        <div class="text-xs text-gray-400 mb-1">{{ t('c_jurisdictions.show.review_issues', 'Review issues') }}</div>
                        <div class="flex flex-wrap gap-1.5">
                            <span v-if="review.is_orphan"
                                  class="px-2 py-0.5 rounded text-xs bg-red-900 text-red-200 border border-red-700">
                                {{ t('c_jurisdictions.show.badge_orphan', 'orphan') }}
                            </span>
                            <span v-if="review.is_population_gap"
                                  class="px-2 py-0.5 rounded text-xs bg-amber-900 text-amber-200 border border-amber-700">
                                {{ t('c_jurisdictions.show.badge_no_pop', 'no population') }}
                            </span>
                            <span v-if="review.is_aggregation_discrepancy"
                                  class="px-2 py-0.5 rounded text-xs bg-amber-900 text-amber-200 border border-amber-700"
                                  :title="t('c_jurisdictions.show.discrepancy_title', { pct: writtenText(review.rollup_delta_pct) })">
                                {{ t('c_jurisdictions.show.badge_pop_discrepancy', 'pop discrepancy') }}
                            </span>
                            <span v-if="review.is_sovereign_territory"
                                  class="px-2 py-0.5 rounded text-xs bg-blue-900 text-blue-200 border border-blue-700">
                                {{ t('c_jurisdictions.show.badge_territory', 'territory') }}
                            </span>
                            <span v-if="review.parent_iso_differs"
                                  class="px-2 py-0.5 rounded text-xs bg-emerald-900 text-emerald-200 border border-emerald-700"
                                  :title="t('c_jurisdictions.show.cross_iso_title', { via: review.parent_assigned_via })">
                                {{ t('c_jurisdictions.show.badge_cross_iso', 'cross-iso parent') }}
                            </span>
                        </div>
                        <div v-if="review.parent_assigned_via && !review.parent_iso_differs" class="text-[11px] text-gray-300 mt-1">
                            {{ t('c_jurisdictions.show.parent_via_label', 'parent assigned via') }}
                            <span class="font-mono text-gray-400">{{ review.parent_assigned_via }}</span>
                        </div>
                        <div v-if="directChildOrphans > 0" class="text-[11px] text-amber-400 mt-1">
                            {{ t('c_jurisdictions.show.orphans_n', { count: directChildOrphans }, directChildOrphans) }}
                        </div>
                    </div>

                    <!-- Repair-queue chip (sub-scopes only). Lights up when this
                         jurisdiction appears in any open geodata flag; the full
                         Data Review & Repair queue lives at planet scope, so
                         the chip links there. Setup-window only. -->
                    <div v-if="setupToolsVisible && !map_acceptance.is_planet_scope && relatedOpenFlagCount > 0"
                         class="bg-gray-800 rounded-lg p-3">
                        <div class="text-xs text-gray-400 mb-1.5">{{ t('c_jurisdictions.show.data_flags', 'Data flags') }}</div>
                        <a :href="planetSlug ? `/jurisdictions/${planetSlug}/map` : '/jurisdictions'"
                           class="inline-block px-2 py-0.5 rounded text-xs bg-amber-900 text-amber-200 border border-amber-700
                                  hover:bg-amber-800 transition-colors">
                            {{ t('c_jurisdictions.show.flags_n', { count: relatedOpenFlagCount }, relatedOpenFlagCount) }}
                        </a>
                    </div>

                    <!-- Region & dataset metadata. Absorbs what used to be
                         three separate cards (geographic context, official
                         languages, data source) — they're all dataset-level
                         iso facts and read more naturally as one block.
                         The card always renders for non-planet rows; planet
                         (no iso meta) hides the meta-derived lines but still
                         shows the data-source line. -->
                    <details v-if="meta || jurisdiction.adm_level > 0 || jurisdiction.source"
                         class="bg-gray-800 rounded-lg p-3 space-y-1.5">
                        <summary class="text-xs text-gray-300 cursor-pointer py-1">{{ t('c_jurisdictions.show.geo_details', 'Geographic details') }}</summary>
                        <div v-if="meta?.boundary_canonical && meta.boundary_canonical !== jurisdiction.name"
                             class="text-xs text-gray-300 italic">
                            {{ meta.boundary_canonical }}
                        </div>
                        <div v-if="meta?.continent" class="text-xs">
                            <span class="text-gray-300">{{ t('c_jurisdictions.show.geo_continent', 'Continent:') }}</span>
                            <span class="text-gray-200 ms-1">{{ meta.continent }}</span>
                        </div>
                        <div v-if="meta?.unsdg_region" class="text-xs">
                            <span class="text-gray-300">{{ t('c_jurisdictions.show.geo_unsdg_region', 'UNSDG region:') }}</span>
                            <span class="text-gray-200 ms-1">{{ meta.unsdg_region }}</span>
                        </div>
                        <div v-if="meta?.unsdg_subregion" class="text-xs">
                            <span class="text-gray-300">{{ t('c_jurisdictions.show.geo_subregion', 'Subregion:') }}</span>
                            <span class="text-gray-200 ms-1">{{ meta.unsdg_subregion }}</span>
                        </div>
                        <div v-if="meta?.world_bank_income_group" class="text-xs">
                            <span class="text-gray-300">{{ t('c_jurisdictions.show.geo_income', 'Income group:') }}</span>
                            <span class="text-gray-200 ms-1">{{ meta.world_bank_income_group }}</span>
                        </div>
                        <!-- Official languages (only meaningful for non-planet rows;
                             Earth's seeded ['en'] gets hidden by the adm_level gate). -->
                        <div v-if="jurisdiction.adm_level > 0 && jurisdiction.official_languages?.length"
                             class="text-xs flex items-baseline flex-wrap gap-1.5">
                            <span class="text-gray-300">{{ t('c_jurisdictions.show.geo_languages', 'Languages:') }}</span>
                            <span
                                v-for="lang in jurisdiction.official_languages"
                                :key="lang"
                                class="inline-block text-[10px] font-mono font-medium px-1.5 py-0 rounded bg-gray-700 text-gray-200 uppercase"
                            >{{ lang }}</span>
                        </div>
                        <!-- Data source — implied detail; small caption-style. -->
                        <div v-if="jurisdiction.source" class="text-[10px] text-gray-300 mt-1">
                            {{ t('c_jurisdictions.show.source_label', 'Source:') }} <span class="text-gray-400 capitalize">{{ jurisdiction.source.replace(/_/g, ' ') }}</span>
                            <span v-if="meta?.year_represented">{{ t('c_jurisdictions.show.geoboundaries_year', { year: meta.year_represented }) }}</span>
                        </div>
                    </details>

                    <!-- "Powers at this level" removed (operator, 2026-08-04).
                         It was a HARD-CODED reference table — `const powersAtLevel`
                         in this file — not a read of any constitutional mechanism,
                         so it could never reflect the jurisdiction actually on
                         screen. It also read wrong here by construction: in the
                         viewer every jurisdiction IS the most-encompassing one
                         relative to its own children, so a fixed joint/reserved
                         split is incomplete at best. It is educational content, and
                         education lives in the surface's Learn flyout. -->

                    <!-- Legislature & Districts link — kept (separate concern from
                         the new viewer's stats panel; legislature browser still
                         owns type_a/b display). -->
                    <!-- P.6.x.3 — Legislature button state machine.
                         Three exclusive states per jurisdiction:
                           1. Pre-apportionment: no button (Earth's Accept
                              Map Data card below handles the planet case).
                           2. Apportioned + no district map: "Create first
                              district map" — drops the operator into the
                              legislature view's `+ new map` flow.
                           3. Apportioned + has district map: existing
                              "View Legislature & Districts" link.
                         The legislature_id only exists post-apportionment
                         (ApportionmentSeedCommand creates one per parent
                         jurisdiction with children), so `v-if="legislature_id"`
                         naturally gates state 1 → states 2/3. -->
                    <template v-if="legislature_id">
                        <!-- FE-C2 — seated chamber: the CTA splits into
                             "Chamber" (the legislature-home surface) +
                             "District map" (the mapper). -->
                        <a v-if="chamber_seated"
                           :href="`/legislatures/${legislature_id}/chamber`"
                           class="block w-full text-center text-xs font-medium px-3 py-2 rounded
                                  bg-amber-800 hover:bg-amber-700 text-amber-100 transition-colors">
                            {{ t('c_jurisdictions.show.chamber_link', 'Chamber →') }}
                        </a>
                        <!-- The Districts link moved UP to "View Legislature" under
                             the jurisdiction name (operator 2026-09-05). Only the
                             no-map "Create first district map" CTA remains here. -->
                        <a v-if="setupToolsVisible && !has_district_map"
                           :href="`/legislatures/${jurisdiction.slug}/districts`"
                           class="block w-full text-center text-xs font-medium px-3 py-2 rounded
                                  bg-violet-800 hover:bg-violet-700 text-violet-100 transition-colors">
                            {{ t('c_jurisdictions.show.create_first_map', 'Create first district map →') }}
                        </a>
                        <!-- Current election for this chamber (latest
                             non-cancelled; live phases outrank certified). -->
                        <a v-if="current_election"
                           :href="`/elections/${current_election.id}`"
                           class="block w-full text-center text-xs font-medium px-3 py-2 rounded mt-1.5
                                  bg-sky-800 hover:bg-sky-700 text-sky-100 transition-colors">
                            {{ t('c_jurisdictions.show.election_link', { phase: electionPhaseLabel }) }}
                        </a>
                    </template>
                    <!-- State 1 filled (manual-first arc, operator 2026-08-06):
                         pre-apportionment used to show NO button; the operator
                         now activates THIS jurisdiction's legislature here —
                         one at a time — and the buttons above appear on
                         reload. The UI face of apportionment:seed. -->
                    <button v-else-if="setupToolsVisible"
                            type="button"
                            :disabled="activatingLeg"
                            @click="activateLegislature"
                            class="block w-full text-center text-xs font-medium px-3 py-2 rounded
                                   bg-violet-800 hover:bg-violet-700 disabled:opacity-50
                                   text-violet-100 transition-colors">
                        {{ activatingLeg ? t('c_jurisdictions.show.sizing_leg', 'Sizing legislature…') : t('c_jurisdictions.show.activate_leg', 'Activate legislature →') }}
                    </button>
                    <div v-if="activateLegError" class="text-xs text-red-400 mt-1">
                        {{ activateLegError }}
                    </div>

                    <!-- FE-D0 — public entry to the executive surfaces (the
                         Executive nav section is officeholder-gated, so this
                         CTA is how residents reach the office; public read). -->
                    <a v-if="executive_id"
                       :href="`/executives/${executive_id}`"
                       class="block w-full text-center text-xs font-medium px-3 py-2 rounded mt-1.5
                              bg-indigo-800 hover:bg-indigo-700 text-indigo-100 transition-colors">
                        {{ t('c_jurisdictions.show.executive_link', 'Executive →') }}
                    </a>

                    <!-- FE-E0 — public entry to the court surfaces (dockets +
                         opinions are public record, Art. II §2). -->
                    <a v-if="judiciary_id"
                       :href="`/judiciaries/${judiciary_id}`"
                       class="block w-full text-center text-xs font-medium px-3 py-2 rounded mt-1.5
                              bg-slate-700 hover:bg-slate-600 text-slate-100 transition-colors">
                        {{ t('c_jurisdictions.show.judiciary_link', 'Judiciary →') }}
                    </a>

                    <!-- Data Review & Repair — the flag queue over the imported
                         geodata (planet scope only; the repair plane is global).
                         Read-only once the maps are accepted; the Accept gate
                         below refuses to stamp while open flags exist unless
                         explicitly acknowledged. -->
                    <div v-if="setupToolsVisible && map_acceptance.is_planet_scope" class="border-t border-gray-700 pt-3 mt-2">
                        <GeodataFlagQueue
                            ref="flagQueue"
                            :read-only="!!map_acceptance.map_accepted_at"
                        />
                    </div>

                    <!-- P.6 — Acceptance gate. Visible only at planet scope.
                         Disabled until the ETL has finished and the operator
                         hasn't already accepted. Click stamps map_accepted_at
                         and starts the full-scale autoscale run (every
                         jurisdiction gets a legislature + founding map). -->
                    <div v-if="setupToolsVisible && map_acceptance.is_planet_scope" class="border-t border-gray-700 pt-3 mt-2">
                        <div v-if="map_acceptance.map_accepted_at"
                             class="bg-emerald-900/40 border border-emerald-700 rounded-lg p-3 text-emerald-200">
                            <div class="text-xs uppercase tracking-wider mb-1">{{ t('c_jurisdictions.show.maps_accepted', 'Maps accepted') }}</div>
                            <div class="text-sm">{{ formatTime(map_acceptance.map_accepted_at) }}</div>
                            <div v-if="map_acceptance.apportionment_completed_at" class="text-xs text-emerald-300 mt-1">
                                {{ t('c_jurisdictions.show.apportionment_completed', { when: formatTime(map_acceptance.apportionment_completed_at) }) }}
                            </div>
                            <div v-else class="text-xs text-emerald-300 mt-1 italic">
                                {{ t('c_jurisdictions.show.sizing_every', 'Sizing every legislature…') }}
                            </div>
                            <a href="/setup/step/3"
                               class="mt-2 block w-full text-center text-xs font-medium px-3 py-1.5 rounded
                                      bg-emerald-800 hover:bg-emerald-700 text-emerald-100
                                      border border-emerald-600 transition-colors">
                                {{ t('c_jurisdictions.show.watch_build', 'Watch the full-scale build →') }}
                            </a>
                            <!-- Reopen — clears map_accepted_at so the repair
                                 window comes back. Only while setup is still
                                 incomplete (the backend 403s afterwards). -->
                            <button v-if="!setupComplete"
                                    type="button"
                                    @click="reopenMaps"
                                    :disabled="reopening"
                                    class="mt-2 block w-full text-center text-xs font-medium px-3 py-1.5 rounded
                                           bg-gray-800 hover:bg-gray-700 disabled:opacity-50
                                           text-gray-300 border border-gray-600 transition-colors">
                                {{ reopening ? t('c_jurisdictions.show.reopening', 'Reopening…') : t('c_jurisdictions.show.reopen_map', 'Reopen map data') }}
                            </button>
                            <div v-if="reopenError" class="mt-1 text-xs text-red-400">
                                {{ reopenError }}
                            </div>
                            <!-- THE RE-HOOK (2026-08-06): starts/resumes the
                                 deferred planet-wide build when the manual
                                 mapping arc is done. Idempotent backend. -->
                            <button type="button"
                                    :disabled="rehooking"
                                    @click="startPlanetGeneration"
                                    class="mt-2 block w-full text-center text-xs font-medium px-3 py-1.5 rounded
                                           bg-violet-900/40 hover:bg-violet-900/70 disabled:opacity-50
                                           text-violet-200 border border-violet-600 transition-colors">
                                {{ rehooking ? t('c_jurisdictions.show.starting', 'Starting…') : t('c_jurisdictions.show.start_generation', 'Start planet-wide generation →') }}
                            </button>
                            <div v-if="rehookMsg" class="mt-1 text-xs text-gray-400">{{ rehookMsg }}</div>
                        </div>
                        <template v-else>
                        <!-- THE THREE ACTIVATION MODES (2026-08-08): chooses
                             what acceptance STARTS, not whether it accepts. -->
                        <select v-model="scaleMode" :aria-label="t('c_jurisdictions.show.activation_mode_aria', 'Activation mode')"
                                class="mb-2 w-full bg-gray-800 border border-gray-700 rounded px-3 py-1.5 text-xs text-white focus:outline-none focus:border-emerald-500">
                            <option v-for="o in MODE_OPTS" :key="o.v" :value="o.v">{{ o.t }}</option>
                        </select>
                        <button type="button"
                                @click="acceptMaps()"
                                :disabled="acceptingMaps"
                                class="block w-full text-center text-sm font-semibold px-3 py-2.5 rounded
                                       bg-blue-700 hover:bg-blue-600 disabled:bg-gray-700 disabled:cursor-not-allowed
                                       text-white transition-colors">
                            {{ acceptingMaps ? t('c_jurisdictions.show.accepting', 'Accepting…') : t('c_jurisdictions.show.accept_continue_amp', 'Accept Map Data &amp; Continue →') }}
                        </button>
                        </template>
                        <div v-if="acceptError" class="mt-2 text-xs text-red-400">
                            {{ acceptError }}
                        </div>
                    </div>
                </div>

                <!-- Hovered context feature -->
                <div v-if="hoveredFeature" class="mx-4 mb-4 p-3 bg-blue-900/40 border border-blue-700 rounded-lg">
                    <div class="text-xs text-blue-300 mb-1">
                        {{ hoveredFeature.depth === 0 ? t('c_jurisdictions.show.hover_adjacent', 'Adjacent') : hoveredFeature.depth === 1 ? t('c_jurisdictions.show.hover_parent', 'Parent region') : t('c_jurisdictions.show.hover_wider', 'Wider region') }}
                    </div>
                    <div class="text-sm font-semibold text-white">{{ hoveredFeature.name }}</div>
                    <div class="text-xs text-gray-300 mt-1">
                        {{ t('c_jurisdictions.show.population_n', { n: localeFmt.number(hoveredFeature.population) }) }}
                    </div>
                    <div v-if="hoveredFeature.child_count > 0" class="text-xs text-gray-400">
                        {{ t('c_jurisdictions.show.members_n', { n: hoveredFeature.child_count }) }}
                    </div>
                    <div v-else class="text-xs text-gray-300 italic">{{ t('c_jurisdictions.show.no_subdivisions', 'No further sub-divisions') }}</div>
                </div>

                <!-- Hovered child -->
                <div v-if="hoveredChild" class="mx-4 mb-4 p-3 bg-green-900/40 border border-green-700 rounded-lg">
                    <div class="text-xs text-green-300 mb-1">{{ t('c_jurisdictions.show.hovering', 'Hovering') }}</div>
                    <div class="text-sm font-semibold text-white">{{ hoveredChild.name }}</div>
                    <div class="text-xs text-gray-300 mt-1">
                        {{ t('c_jurisdictions.show.population_n', { n: localeFmt.number(hoveredChild.population) }) }}
                    </div>
                    <div v-if="hoveredChild.child_count > 0" class="text-xs text-gray-400">
                        {{ t('c_jurisdictions.show.members_n', { n: hoveredChild.child_count }) }}
                    </div>
                    <div v-else class="text-xs text-gray-300 italic">{{ t('c_jurisdictions.show.no_subdivisions', 'No further sub-divisions') }}</div>
                </div>

                <!-- No children notice -->
                <div v-if="!hasChildren" class="mx-4 mb-4 p-3 bg-gray-800 rounded-lg text-sm text-gray-400 italic">
                    {{ t('c_jurisdictions.show.most_local', 'This is the most local jurisdiction level available.') }}
                </div>
            </aside>

            <!-- Right panel: map -->
            <div class="jurisdiction-map-panel relative">
                <div v-if="loading" class="absolute inset-0 z-[1000] flex items-center justify-center bg-gray-950/70">
                    <div class="text-white text-lg font-medium">{{ t('c_jurisdictions.show.loading_map', 'Loading map…') }}</div>
                </div>
                <div id="jurisdiction-map" class="w-full h-full" role="region"
                     :aria-label="t('c_jurisdictions.show.head_title', 'Jurisdiction map')"></div>

                <!-- Loading-raster banner — visible while WorldPop tiles
                     fetch on a cold-cache zoom/pan. Wired to the
                     TileLayer's `loading`/`load` events; auto-hides when
                     the visible viewport is fully cached. -->
                <div v-if="rasterLoading"
                     class="absolute top-3 left-1/2 -translate-x-1/2 z-[1001]
                            px-3 py-1.5 rounded-full
                            bg-indigo-900/85 border border-indigo-600 text-indigo-100
                            text-xs font-medium shadow-lg
                            flex items-center gap-2">
                    <span class="inline-block w-2 h-2 rounded-full bg-indigo-300 animate-pulse"></span>
                    {{ t('c_jurisdictions.show.loading_raster', 'Loading population raster…') }}
                </div>

                <!-- P.6.x.2 — Map controls stack. Mirrors the District Mapper's
                     pattern (Legislature/Show.vue) so the two viewers feel
                     consistent: top-right column, identical button styling,
                     localStorage-persisted state that survives drill-down. -->
                <div class="jurisdiction-map-controls absolute top-3 right-3 z-[1001] flex flex-col gap-1"
                     role="group" :aria-label="t('c_jurisdictions.show.layers_label', 'Map layers')">
                    <button
                        type="button"
                        @click="showNames = !showNames"
                        :aria-pressed="showNames"
                        :title="t('c_jurisdictions.show.toggle_names', 'Toggle jurisdiction name labels')"
                        class="px-2 py-1 rounded text-xs border transition-colors select-none"
                        :class="showNames
                            ? 'bg-violet-700 border-violet-500 text-white'
                            : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                    >{{ t('c_jurisdictions.show.btn_names', 'Names') }}</button>
                    <button
                        type="button"
                        @click="showPop = !showPop"
                        :aria-pressed="showPop"
                        :title="t('c_jurisdictions.show.toggle_pop', 'Toggle population number under each name')"
                        class="px-2 py-1 rounded text-xs border transition-colors select-none"
                        :class="showPop
                            ? 'border-transparent text-white'
                            : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                        :style="showPop ? { backgroundColor: 'var(--wong-orange)', borderColor: 'var(--wong-orange)' } : null"
                    >{{ t('c_jurisdictions.show.btn_population', 'Population') }}</button>
                    <button
                        type="button"
                        @click="showMembers = !showMembers"
                        :aria-pressed="showMembers"
                        :title="t('c_jurisdictions.show.toggle_members', 'Toggle direct-child count (“members”) under each name')"
                        class="px-2 py-1 rounded text-xs border transition-colors select-none"
                        :class="showMembers
                            ? 'border-transparent text-white'
                            : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                        :style="showMembers ? { backgroundColor: 'var(--wong-skyblue)', borderColor: 'var(--wong-skyblue)' } : null"
                    >{{ t('c_jurisdictions.show.btn_members', 'Members') }}</button>
                    <button
                        type="button"
                        @click="showRaster = !showRaster"
                        :aria-pressed="showRaster"
                        :title="t('c_jurisdictions.show.toggle_raster', 'Toggle WorldPop population density raster overlay')"
                        class="px-2 py-1 rounded text-xs border transition-colors select-none"
                        :class="showRaster
                            ? 'bg-indigo-700 border-indigo-500 text-white'
                            : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                    >{{ t('c_jurisdictions.show.btn_raster', 'Raster') }}</button>
                </div>
            </div>

            <!-- The places inside, as a list (phone, tablet, car). On a television the map has the room, and
                 "Places inside" above the map opens the list as a page. A tap on a
                 row moves the map to that place; "Open" goes to its own map. -->
            <aside v-if="mapTools.readOnlyList && !mapTools.arrowKeyList && hasChildren" class="jurisdiction-places"
                   :aria-label="t('c_personal.mro_places_title')">
                <ReadOnlyMapList :rows="placeRows"
                                 :title="t('c_personal.mro_places_title')"
                                 :empty-text="loading ? t('c_personal.mro_loading') : t('c_personal.mro_places_empty')"
                                 :selected-id="selectedPlace"
                                 :arrow-keys="mapTools.arrowKeyList"
                                 :open-label="t('c_personal.mro_open')"
                                 :show-seats="false"
                                 @focus="focusPlace"
                                 @open="row => openMap(row.id)" />
            </aside>
    </div>

    <!-- Acknowledge-open-flags modal — shown when accept-maps 422s with
         requires_acknowledgment. The operator can accept anyway, but only
         after explicitly ticking the acknowledgment. -->
    <div v-if="setupToolsVisible && showAckModal"
         class="fixed inset-0 z-[2000] flex items-center justify-center bg-gray-950/80 px-4"
         @click.self="showAckModal = false">
        <div class="w-full max-w-md bg-gray-900 border border-gray-700 rounded-lg shadow-2xl">
            <div class="px-4 py-3 border-b border-gray-800">
                <div class="text-sm font-semibold text-white">{{ t('c_jurisdictions.show.ack_title', 'Open data flags remain') }}</div>
            </div>
            <div class="px-4 py-3 space-y-3 text-sm">
                <p class="text-gray-400 text-xs">
                    {{ t('c_jurisdictions.show.ack_body', 'The data review scan still has unresolved flags. You can repair or accept them individually in the panel on the left, or accept the map data anyway. The flags stay on record.') }}
                </p>
                <div class="flex flex-wrap gap-1.5">
                    <span v-if="ackOpenFlags.critical > 0"
                          class="px-2 py-0.5 rounded text-xs bg-red-900 text-red-200 border border-red-700">
                        {{ t('c_jurisdictions.show.ack_critical', { n: ackOpenFlags.critical }) }}
                    </span>
                    <span v-if="ackOpenFlags.warning > 0"
                          class="px-2 py-0.5 rounded text-xs bg-amber-900 text-amber-200 border border-amber-700">
                        {{ t('c_jurisdictions.show.ack_warning', { n: ackOpenFlags.warning }) }}
                    </span>
                    <span v-if="ackOpenFlags.info > 0"
                          class="px-2 py-0.5 rounded text-xs bg-gray-700 text-gray-300 border border-gray-600">
                        {{ t('c_jurisdictions.show.ack_info', { n: ackOpenFlags.info }) }}
                    </span>
                </div>
                <label class="flex items-start gap-2 text-gray-200 text-xs">
                    <input type="checkbox" v-model="ackChecked" class="mt-0.5" />
                    <span>
                        {{ t('c_jurisdictions.show.ack_n', { count: ackOpenTotal }, ackOpenTotal) }}
                    </span>
                </label>
                <div v-if="acceptError" class="text-xs text-red-400">{{ acceptError }}</div>
            </div>
            <div class="flex items-center justify-end gap-2 px-4 py-3 border-t border-gray-800">
                <button type="button" @click="showAckModal = false"
                        class="px-3 py-1.5 rounded text-xs font-medium text-gray-300 hover:text-white transition-colors">
                    {{ t('c_jurisdictions.show.btn_cancel', 'Cancel') }}
                </button>
                <button type="button"
                        @click="acceptMaps(true)"
                        :disabled="!ackChecked || acceptingMaps"
                        class="px-4 py-1.5 rounded text-xs font-semibold text-white
                               bg-blue-700 hover:bg-blue-600 disabled:bg-gray-700 disabled:cursor-not-allowed
                               transition-colors">
                    {{ acceptingMaps ? t('c_jurisdictions.show.accepting', 'Accepting…') : t('c_jurisdictions.show.accept_continue', 'Accept Map Data & Continue →') }}
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import GeodataFlagQueue from '@/Components/Geodata/GeodataFlagQueue.vue'
import ReadOnlyMapList from '@/Components/Legislature/ReadOnlyMapList.vue'
import { mapToolsFor } from '@/Components/Legislature/mapTools'
import { useDeviceMode } from '@/lib/deviceMode'
import { csrfFetch } from '@/lib/csrf'
import { webBackgroundInsteadOfLocal, webBackgroundForMissingLocal, backgroundFileFor, BASEMAP_CREDIT } from '@/lib/protomapsBasemap.js'
import { MAP_STEPS, attachLabelRoom, floorZoom, labelOn, openingBounds } from '@/lib/mapView'
import L from 'leaflet'
import { attachMapRemote, mapRemoteWords } from '@/lib/mapRemote'
import { compactText, writtenText } from '@/lib/numberText.js';
import { nameZoomButtons } from '@/lib/mapWords.js'
import 'leaflet/dist/leaflet.css'

// Desktop keeps the sidebar beside the map. Narrow screens switch between
// the map and its details, keeping the same Leaflet instance and navigation.
defineOptions({
    // 'flush', not 'wide': this is a full-bleed tool surface, not a scrolling
    // document. See the note at the top of <template> for what 'wide' cost.
    layout: (h, page) => h(AppShellV2, { variant: 'flush', compactFooter: true, class: 'app-shell--jurisdiction-map' }, () => page),
})

const { t } = useI18n()

// Which tools this screen shows. The setup tools (accept, reopen, activate, the repair
// queue) show in the desktop mode only; every other mode gets the map and a list of the
// places inside. This hides tools, it grants nothing: the server checks every write itself.
const { mode: deviceMode } = useDeviceMode()
const mapTools   = computed(() => mapToolsFor(deviceMode.value))
const hasEditors = computed(() => mapTools.value.editors)

const props = defineProps({
    surface:             { type: Object, default: null },
    jurisdiction:        Object,
    ancestors:           Array,
    childCount:          Number,
    hasChildren:         Boolean,
    directChildOrphans:  { type: Number, default: 0 },
    // P.6 Inertia props
    meta:                { type: Object, default: null },
    review:              { type: Object, default: () => ({}) },
    map_acceptance:      { type: Object, default: () => ({ is_planet_scope: false }) },
    legislature_id:      String,
    executive_id:        String,
    judiciary_id:        String,
    has_district_map:    { type: Boolean, default: false },
    // FE-C2 — true when the legislature has current members: the CTA
    // splits into "Chamber" + "District map".
    chamber_seated:      { type: Boolean, default: false },
    // Current election for this jurisdiction's legislature ({ id, status })
    // or null — drives the "Election" CTA under the legislature link.
    current_election:    { type: Object, default: null },
})

// `powersAtLevel` deleted with its panel (operator, 2026-08-04). It was a
// hard-coded literal, wired to nothing — no constitutional mechanism produced
// it and none consumed it — so it could not describe the jurisdiction on
// screen. See the note where the panel used to render.


const loading        = ref(true)
const hoveredFeature = ref(null)
const hoveredChild   = ref(null)
const mobileDetails  = ref(false)
const detailsToggle  = ref(null)
const compactViewport = window.matchMedia('(max-width: 64rem)')
const onViewportChange = () => { if (!compactViewport.matches) mobileDetails.value = false }
async function closeDetails() {
    if (!mobileDetails.value) return
    mobileDetails.value = false
    await nextTick()
    detailsToggle.value?.focus()
}

// P.6 — review-badges + accept-maps state
const acceptingMaps = ref(false)
const acceptError   = ref('')

// ACTIVATE LEGISLATURE (manual-first arc, operator 2026-08-06): the state-1
// slot of the legislature button machine — sizes THIS jurisdiction's
// legislature (apportionment:seed, cube-root law), then reloads so the
// Chamber / District-map buttons appear. Operator-only; backend idempotent.
const isOperator       = computed(() => !! usePage().props.auth?.user?.is_operator)
const activatingLeg    = ref(false)
const activateLegError = ref('')

async function activateLegislature() {
    if (!setupToolsVisible.value || activatingLeg.value) return
    activatingLeg.value = true
    activateLegError.value = ''
    try {
        const res = await csrfFetch(`/api/jurisdictions/${props.jurisdiction.id}/activate-legislature`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    '{}',
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            activateLegError.value = data.error || t('c_jurisdictions.show.activation_failed', { status: res.status })
            return
        }
        router.reload()
    } catch (e) {
        activateLegError.value = String(e?.message || e)
    } finally {
        activatingLeg.value = false
    }
}

// THE THREE ACTIVATION MODES + RE-HOOK (operator, 2026-08-08) — mirrors
// Step 2's dropdown. eager = full build on accept; population = CLK-06
// boots places as residents arrive; manual = Activate controls only.
const MODE_OPTS = [
    { v: 'eager',      t: t('c_jurisdictions.show.mode_eager', 'Activate & Scale Institutions Now') },
    { v: 'population', t: t('c_jurisdictions.show.mode_population', 'Activate & Scale Institutions As Players Join') },
    { v: 'manual',     t: t('c_jurisdictions.show.mode_manual', 'Activate & Scale Institutions Manually') },
]
const scaleMode = ref('eager')
const rehooking = ref(false)
const rehookMsg = ref('')

async function startPlanetGeneration() {
    if (!setupToolsVisible.value || rehooking.value) return
    rehooking.value = true
    rehookMsg.value = ''
    try {
        const res = await csrfFetch('/api/jurisdictions/accept-maps', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({ jurisdiction_id: props.jurisdiction.id, start_autoscale: true }),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            rehookMsg.value = data.error || t('c_jurisdictions.show.start_failed', { status: res.status })
            return
        }
        rehookMsg.value = data.autoscale_run_id
            ? t('c_jurisdictions.show.generation_running', { run: String(data.autoscale_run_id).slice(0, 8) })
            : t('c_jurisdictions.show.generation_started', 'Planet-wide generation started.')
    } catch (e) {
        rehookMsg.value = String(e?.message || e)
    } finally {
        rehooking.value = false
    }
}

// Data Review & Repair plane — the acceptance gate now refuses to stamp
// map_accepted_at while open geodata_flags exist unless the operator
// explicitly acknowledges them (422 requires_acknowledgment → modal).
const showAckModal  = ref(false)
const ackOpenFlags  = ref({ critical: 0, warning: 0, info: 0 })
const ackChecked    = ref(false)
const flagQueue     = ref(null)   // GeodataFlagQueue ref — refreshed after reopen

// Reopen-maps affordance (post-acceptance, pre-setup-completion only).
const reopening     = ref(false)
const reopenError   = ref('')

// Setup completeness from the shared Inertia 'instance' prop — the repair
// window (and the reopen affordance) only exists while setup is incomplete.
const page = usePage()
const setupComplete = computed(() => Boolean(props.map_acceptance.setup_completed_at)
    || page.props.shellInstance?.setupComplete === true || page.props.instance?.setupComplete === true)
// Setup tools require an explicit unfinished setup, not simply missing state.
const setupToolsVisible = computed(() => hasEditors.value && isOperator.value && !setupComplete.value
    && (page.props.shellInstance ?? page.props.instance)?.setupComplete === false)

function openMap(slug) {
    if (slug) router.visit(`/jurisdictions/${encodeURIComponent(slug)}/map`, { preserveState: false })
}

const ackOpenTotal = computed(() => {
    const f = ackOpenFlags.value
    return (f.critical || 0) + (f.warning || 0) + (f.info || 0)
})

// P.6.x.2 — toggle state with localStorage persistence (mimics the
// District Mapper pattern from Legislature/Show.vue). Global keys (no scope
// id) so state survives every drill-down: Earth → USA → California keeps
// the toggles intact.
const LS = {
    names:   'jur_label_names',
    pop:     'jur_label_pop',
    members: 'jur_label_members',     // renamed from 'sub' to match District Mapper terminology
    raster:  'jur_overlay_raster',
}
const showNames   = ref(labelOn(localStorage.getItem(LS.names), mapTools.value.readOnlyList))
const showPop     = ref(localStorage.getItem(LS.pop)     === '1')
const showMembers = ref(localStorage.getItem(LS.members) === '1')
const showRaster  = ref(localStorage.getItem(LS.raster)  === '1')

watch(showNames,   v => localStorage.setItem(LS.names,   v ? '1' : '0'))
watch(showPop,     v => localStorage.setItem(LS.pop,     v ? '1' : '0'))
watch(showMembers, v => localStorage.setItem(LS.members, v ? '1' : '0'))
watch(showRaster,  v => localStorage.setItem(LS.raster,  v ? '1' : '0'))

// Loading-raster overlay state. Wired to the TileLayer's `loading`/`load`
// events inside onMounted so the operator sees a small banner while
// out-of-cache tiles generate (~500 ms-2 s each cold). Hidden when all
// requested tiles in the viewport have loaded.
const rasterLoading = ref(false)

// Pretty-print population numbers the same way the District Mapper does:
// 7.99B / 245.0M / 12K / 369 — matches the nameplate density at a glance.
function formatPop(n) {
    if (n == null) return ''
    if (n >= 1_000_000_000) return compactText(n, 1)
    if (n >= 1_000_000)     return compactText(n, 1)
    if (n >= 1_000)         return compactText(n, 0)
    return localeFmt.number(n)
}

const hasAnyReviewBadge = computed(() => {
    const r = props.review || {}
    return r.is_orphan
        || r.is_population_gap
        || r.is_aggregation_discrepancy
        || r.is_sovereign_territory
        || (r.parent_iso_differs && r.parent_assigned_via)
})

function formatTime(iso) {
    if (!iso) return ''
    try {
        const d = new Date(iso)
        if (Number.isNaN(d.getTime())) return iso
        return localeFmt.dateTime(d)
    } catch (e) {
        return iso
    }
}

// WI-9 — activation status line (WF-JUR-01). Maps the bootstrap-tracker
// state onto a badge + caption. No activation row = dormant boundary,
// EXCEPT the planet root whose legislature is founded by the setup wizard
// (the activation engine never files a row for it).
// Election phase label for the "Election" CTA (elections.status vocabulary).
const ELECTION_PHASE_LABELS = {
    scheduled:       t('c_jurisdictions.show.phase_scheduled', 'Scheduled'),
    approval_open:   t('c_jurisdictions.show.phase_approval_open', 'Approval open'),
    finalist_cutoff: t('c_jurisdictions.show.phase_finalist_cutoff', 'Finalist cutoff'),
    ranked_open:     t('c_jurisdictions.show.phase_ranked_open', 'Ranked open'),
    voting_closed:   t('c_jurisdictions.show.phase_voting_closed', 'Voting closed'),
    tabulating:      t('c_jurisdictions.show.phase_tabulating', 'Tabulating'),
    certified:       t('c_jurisdictions.show.phase_certified', 'Certified'),
    audit_rerun:     t('c_jurisdictions.show.phase_audit_rerun', 'Audit rerun'),
    final:           t('c_jurisdictions.show.phase_final', 'Final'),
}
const electionPhaseLabel = computed(() =>
    ELECTION_PHASE_LABELS[props.current_election?.status] ?? props.current_election?.status ?? '')

async function acceptMaps(acknowledge = false) {
    if (!setupToolsVisible.value || acceptingMaps.value) return
    acceptingMaps.value = true
    acceptError.value   = ''
    try {
        // WI-9: apportionment scope = the jurisdiction whose maps are
        // being accepted (the button only renders at planet scope today,
        // so this is the planet root — but the endpoint no longer
        // assumes it).
        const body = { jurisdiction_id: props.jurisdiction.id }
        // Only sent when the operator explicitly acknowledged the open
        // flags in the modal — the backend treats presence of the boolean
        // as the acknowledgment, so a plain accept omits it entirely.
        if (acknowledge) body.acknowledge_open_flags = true
        // THE THREE ACTIVATION MODES (operator, 2026-08-08).
        body.scale_mode = scaleMode.value

        const res = await csrfFetch('/api/jurisdictions/accept-maps', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify(body),
        })
        const data = await res.json().catch(() => ({}))
        // Open geodata flags exist → the backend refuses until the operator
        // acknowledges them. Surface the severity breakdown in a modal.
        if (res.status === 422 && data.requires_acknowledgment) {
            ackOpenFlags.value = data.open_flags || { critical: 0, warning: 0, info: 0 }
            ackChecked.value   = false
            showAckModal.value = true
            return
        }
        if (!res.ok || !data.ok) {
            acceptError.value = data.error || t('c_jurisdictions.show.accept_failed', { status: res.status })
            return
        }
        showAckModal.value = false

        // THE BUTTON SAYS "& CONTINUE" — HONOUR IT (operator, 2026-08-04:
        // "does that take me back to the setup place to go to stage three?").
        // It did not. Acceptance reloaded the card in place and left the
        // operator parked on the viewer, having to find their own way back to
        // the wizard — the same "takes us out of the setup process weirdly
        // enough" complaint as the review link.
        //
        // During setup, the next step genuinely lives in the wizard: Step 2's
        // forward button runs apportionment and moves to Step 3. So send them
        // there. Outside setup there is nowhere to continue TO, so the original
        // reload-in-place is still the right behaviour.
        if (! props.map_acceptance.setup_completed_at) {
            window.location.href = '/setup/step/2'
            return
        }

        // Reload so the page reflects the persisted map_accepted_at + the
        // apportionment-running banner. Server provides the canonical state.
        router.reload({ only: ['map_acceptance'] })
    } catch (e) {
        acceptError.value = String(e?.message || e)
    } finally {
        acceptingMaps.value = false
    }
}

// Reopen the map-data window (clears map_accepted_at server-side; 403 once
// setup is complete). The full-prop reload flips the acceptance card back to
// the button and unlocks the repair queue in one pass.
async function reopenMaps() {
    if (!setupToolsVisible.value || reopening.value) return
    reopening.value  = true
    reopenError.value = ''
    try {
        const res = await csrfFetch('/api/jurisdictions/reopen-maps', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({}),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok || !data.ok) {
            reopenError.value = data.error || t('c_jurisdictions.show.reopen_failed', { status: res.status })
            return
        }
        router.reload({ only: ['map_acceptance'] })
    } catch (e) {
        reopenError.value = String(e?.message || e)
    } finally {
        reopening.value = false
    }
}

// Non-planet scopes: a lightweight "this row shows up in the repair queue"
// chip. One fetch of the open flags, filtered client-side — the flags API
// filters by status/category only, and sub-scope page loads shouldn't cost
// a per-jurisdiction endpoint. Skipped entirely once setup is complete
// (the repair plane is a setup-window concern).
const relatedOpenFlagCount = ref(0)
async function fetchRelatedOpenFlags() {
    try {
        const res = await fetchMap('/api/geodata/flags?status=open', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' },
        })
        if (!res.ok) return
        const data = await res.json().catch(() => ({}))
        const id   = props.jurisdiction.id
        const slugNeedle = `"${props.jurisdiction.slug}"`
        relatedOpenFlagCount.value = (Array.isArray(data.flags) ? data.flags : []).filter(f =>
            f.jurisdiction_id === id
            || f.related_jurisdiction_id === id
            || JSON.stringify(f.payload || {}).includes(slugNeedle)
        ).length
    } catch (e) {
        // silent — the chip is best-effort decoration
    }
}
// Planet root when ancestors exist is always ancestors[0]; that's where the
// repair queue lives, so the chip links there.
const planetSlug = computed(() => props.ancestors?.[0]?.slug ?? null)

// ── Map styles ────────────────────────────────────────────────────────────────
// Transparency strategy (operator review, post-protomaps):
//   - Self polygon: outline only — basemap + raster show through clearly.
//   - Children (interactive): low fill (~0.08-0.10), borders prominent.
//     Hover bumps fill to ~0.30 so the active selection pops.
//   - Ancestors / siblings: progressively DARKER as you move OUT from
//     the active scope. depth=0 (immediate siblings) is barely tinted so
//     they read like "almost the same level as me"; depth=2 (grandparent's
//     siblings, far away) is most opaque so the world fades away from
//     the active jurisdiction. This is the reverse of the original
//     ordering which had depth=0 darkest — the inverted gradient now
//     directs the eye inward to the current scope.
// Result: the WorldPop raster, when toggled on, is unobscured inside the
// current jurisdiction and dims further outside as context distance grows.
const contextStyles = [
    { fillColor: '#94a3b8', fillOpacity: 0.12, color: '#64748b', weight: 0.5 },   // depth 0 — immediate siblings, lightest
    { fillColor: '#64748b', fillOpacity: 0.18, color: '#475569', weight: 0.5 },   // depth 1 — parent's siblings
    { fillColor: '#475569', fillOpacity: 0.25, color: '#334155', weight: 1 },     // depth 2 — far context, darkest
]
const contextHoverStyles = [
    { fillColor: '#e2e8f0', fillOpacity: 0.22, color: '#64748b', weight: 0.8 },
    { fillColor: '#cbd5e1', fillOpacity: 0.30, color: '#475569', weight: 1 },
    { fillColor: '#94a3b8', fillOpacity: 0.40, color: '#334155', weight: 1.5 },
]
const contextLabelClasses = ['jl-d0', 'jl-d1', 'jl-d2']

const childStyle       = { fillColor: '#4a7c59', fillOpacity: 0.10, color: '#2d4a35', weight: 1 }
const childHoverStyle  = { fillColor: '#6aad80', fillOpacity: 0.35, color: '#1a2e1f', weight: 2 }
const selfOutlineStyle = { fillOpacity: 0, color: '#94a3b8', weight: 2, dashArray: '5,5' }
const leafOutlineStyle = { fillColor: '#4a7c59', fillOpacity: 0.15, color: '#2d4a35', weight: 2 }

// Map ref hoisted to module scope so the raster-overlay watcher can mutate
// layers after onMounted. Initialised inside onMounted; layers added after.
let mapInstance = null
let mapResizeObserver = null

// ── The list of places inside (read-only modes) ─────────────────────────────
// The rows come from the same children layer the map draws. Nothing more is asked
// of the server for the list.
const placeRows     = ref([])
const selectedPlace = ref(null)
let placeLayers = null   // slug → the shapes of that place on the map, set when the map is built

// A tap on a row: light the place up and move the map to it. Nothing is saved.
function focusPlace(row) {
    if (!mapInstance || !placeLayers) return
    const lit = (slug, hover) => (placeLayers.get(slug) || []).forEach(({ featureLayer, defaultStyle }) => {
        try { featureLayer.setStyle(hover ? childHoverStyle : defaultStyle) } catch (e) {}
    })
    if (selectedPlace.value) lit(selectedPlace.value, false)
    selectedPlace.value = row.id
    lit(row.id, true)
    // The first shape is the place itself; the others are its copies one world east and west.
    const first = (placeLayers.get(row.id) || [])[0]?.featureLayer
    try {
        const bounds = first?.getBounds()
        if (bounds?.isValid()) mapInstance.fitBounds(bounds, { padding: [40, 40] })
    } catch (e) {}
}
let initialMapBounds = null
function fitInitialMap(bounds) {
    initialMapBounds = bounds
    const el = mapInstance?.getContainer()
    if (el?.clientWidth && el?.clientHeight) {
        mapInstance.fitBounds(openingBounds(bounds) ?? bounds, { padding: [10, 10] })
        initialMapBounds = null
    }
}
function minimumMapZoom(el) {
    // A portrait phone must be able to fit the world horizontally. The former
    // height-only floor forced it several zoom levels in before anyone panned.
    return compactViewport.matches
        ? Math.max(0, Math.floor(Math.log2(Math.min(el.clientWidth, el.clientHeight) / 256)))
        : floorZoom(el.clientHeight)
}
const mapRequests = new AbortController()
const fetchMap = (url, options = {}) => fetch(url, { ...options, signal: mapRequests.signal })
onBeforeUnmount(() => {
    mapRequests.abort()
    compactViewport.removeEventListener('change', onViewportChange)
    mapResizeObserver?.disconnect()
    mapInstance?.remove()
    mapInstance = null
    placeLayers = null
})
let rasterLayer = null   // L.TileLayer — see P.6.x.1

function applyRasterOverlay() {
    if (!mapInstance) return
    if (showRaster.value) {
        if (!rasterLayer) {
            // Tile coords are EPSG:3857 (Web Mercator) which is what the
            // server's RasterTileController generates and what Leaflet's
            // TileLayer expects by default. No per-jurisdiction URL — same
            // layer serves every scope, naturally including Earth.
            rasterLayer = L.tileLayer('/api/rasters/{z}/{x}/{y}.png', {
                minZoom: 0,
                // maxNativeZoom, NOT maxZoom: past z12 (the backend's deepest
                // real tile) Leaflet CSS-upscales the z12 tiles instead of
                // clamping the whole map's zoom to 12 while the overlay is on —
                // a layer `maxZoom` forcibly yanks a zoomed-in viewer back out
                // the moment the raster toggles on. Same fix as Districts.vue.
                maxNativeZoom: 12,
                opacity: 0.7,
                tms: false,
                attribution: `${t('c_jurisdictions.show.attr_population', 'Population')} &copy; <a href="https://www.worldpop.org/" target="_blank" rel="noopener">WorldPop</a>`,
                // Prevent the "doubled opacity" flicker during zoom: don't
                // hold stretched parent-zoom tiles while new tiles load. The
                // semi-transparent overlay stacks visually when old + new
                // coexist, so we let the layer go blank for the zoom
                // duration and refill once the zoom settles.
                keepBuffer:        0,
                updateWhenZooming: false,
                updateWhenIdle:    true,
            })
            // Loading-banner wiring: TileLayer emits 'loading' when the first
            // tile starts fetching for a given viewport, and 'load' when all
            // currently-requested tiles have arrived. Bind to the
            // rasterLoading ref so the template banner shows/hides.
            rasterLayer.on('loading', () => { rasterLoading.value = true })
            rasterLayer.on('load',    () => { rasterLoading.value = false })
        }
        if (!mapInstance.hasLayer(rasterLayer)) {
            rasterLayer.addTo(mapInstance)
            // Default tilePane (z=200) sits above the protomaps basemapPane
            // (z=150) and below the polygon overlayPane (z=400) — exactly
            // where the population overlay belongs. No bringToBack/Front
            // calls needed; the pane stack handles ordering.
        }
    } else if (rasterLayer && mapInstance.hasLayer(rasterLayer)) {
        mapInstance.removeLayer(rasterLayer)
        rasterLoading.value = false   // hide banner when toggled off mid-load
    }
}

watch(showRaster, () => applyRasterOverlay())

onMounted(async () => {
    compactViewport.addEventListener('change', onViewportChange)
    // Sub-scope repair-queue chip (planet scope mounts the full queue instead).
    if (setupToolsVisible.value && !props.map_acceptance.is_planet_scope) {
        fetchRelatedOpenFlags()
    }

    // Dynamic minZoom: prevent the operator from zooming out further than
    // the point at which the world fills the viewport vertically. Below
    // that, Leaflet would render empty grey space above/below the world
    // copy, which the ±360° wrap clones can't fix because they're
    // longitudinal. We compute the floor zoom based on container height:
    //   World pixel height at zoom z = 256 × 2^z
    //   Solve 256 × 2^z = container height → z = log2(h / 256)
    const mapEl    = document.getElementById('jurisdiction-map')
    const dynamicMinZoom = minimumMapZoom(mapEl)

    const map = L.map('jurisdiction-map', {
        ...MAP_STEPS,
        zoomControl:    true,
        // Infinite east-west panning: when the user crosses the antimeridian
        // the view snaps to the equivalent point on the original copy of the
        // world. Combined with the ±360° polygon clones added below this
        // gives the same wraparound behavior as the raster TileLayer.
        worldCopyJump:  true,
        minZoom:        dynamicMinZoom,
        // Vertical lock: prevent panning past the world's lat extent so
        // blank grey space never appears above the north pole or below
        // the south pole. The longitude range is intentionally wide
        // (±540° = 1.5 world widths each direction) so worldCopyJump's
        // antimeridian wrap continues to work — only the latitude is
        // actually constrained. 85.05° is the standard Web Mercator
        // upper-bound (the projection diverges at the poles).
        maxBounds:          [[-85.05, -540], [85.05, 540]],
        maxBoundsViscosity: 1.0,
    })
    mapInstance = map
    // TV remote: OK enters the map, the arrows move it, Back leaves it (lane E1).
    attachMapRemote(map, mapRemoteWords(t))
    if (mapTools.value.readOnlyList) attachLabelRoom(map)
    nameZoomButtons(map, t)
    mapResizeObserver = new ResizeObserver(() => {
        if (!mapInstance || !mapEl.clientWidth || !mapEl.clientHeight) return
        map.setMinZoom(minimumMapZoom(mapEl))
        map.invalidateSize({ animate: false, debounceMoveend: true })
        if (initialMapBounds) fitInitialMap(initialMapBounds)
    })
    mapResizeObserver.observe(mapEl)

    // Attribution: TileLayer / Protomaps each contribute their own strings
    // automatically via Leaflet's attribution control. The GeoJSON polygon
    // layer doesn't, so we register the boundary-data attribution explicitly
    // here once. Mirrors the WorldPop attribution on the raster TileLayer
    // below — every dataset surfacing on the map gets credit.
    //
    // Also drop the Ukrainian-flag emoji that Leaflet ships in its default
    // prefix — we want the attribution control to credit the library
    // without making a geopolitical statement. We keep "Leaflet" itself
    // linked as the project's open-source norm requires.
    map.attributionControl.setPrefix(
        '<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>'
    )
    map.attributionControl.addAttribution(
        `${t('c_jurisdictions.show.attr_boundaries', 'Boundaries')} &copy; <a href="https://www.geoboundaries.org/" target="_blank" rel="noopener">geoBoundaries</a>`
    )

    // Explicit layer panes to guarantee z-order regardless of layer-add
    // sequencing. Leaflet's default tilePane (z=200) hosts the WorldPop
    // raster TileLayer; the protomaps basemap goes in a custom pane below
    // it (z=150) so the population overlay sits ABOVE the cartography. The
    // polygon overlayPane (z=400) sits above both as usual.
    map.createPane('basemapPane')
    map.getPane('basemapPane').style.zIndex = 150

    // Belt-and-suspenders for the sticky hover: if the cursor leaves the map
    // entirely (off the page or onto a sidebar element), Leaflet doesn't
    // always fire per-feature mouseout — explicitly clear any lingering
    // highlight here.
    map.on('mouseout', () => {
        if (_currentHover) _clearCurrentHover()
        hoveredFeature.value = null
        hoveredChild.value   = null
    })

    // Protomaps PMTiles base tiles. Lookup order, picked the first to match:
    //
    //   1. Latest dated bundle in the operator's protomaps directory
    //      (bind-mounted at /var/www/html/public/maps/protomaps via
    //      docker-compose.yml, defaulting to
    //      D:\fair-constitution-map-files\protomaps_pmtiles). Resolved by
    //      GET /api/maps/latest-pmtiles which scans the folder and returns
    //      the lexicographically-latest *.pmtiles filename — YYYYMMDD names
    //      naturally sort to date-order, so dropping a new dated bundle
    //      auto-replaces the active one on next page load.
    //
    //   2. Legacy single-file location at /maps/world.pmtiles — kept for
    //      backward compat with operators who haven't moved to the dated
    //      directory pattern yet.
    //
    //   3. Remote URL via VITE_PROTOMAPS_URL env — e.g. the public planet
    //      demo bucket (https://demo-bucket.protomaps.com/v4.pmtiles).
    //      Streamed via HTTP range requests so the browser only downloads
    //      the visible tiles (~hundreds of KB per session) regardless of
    //      the bundle's full size.
    //
    //   4. Nothing configured → polygon-only "ocean blue" rendering.
    try {
        const protomaps = await import('protomaps-leaflet')
        // namedFlavor isn't re-exported from protomaps-leaflet — it lives in
        // the sibling @protomaps/basemaps package (transitive dep). Importing
        // it here gives us the Flavor object that paintRules / labelRules
        // need; without it the basemap layer silently fails to initialise.
        const basemaps = await import('@protomaps/basemaps')
        if (mapRequests.signal.aborted) return
        let pmtilesUrl = null
        // W-0718: the background choice of the operator. Web only: no local layer is built.
        const webOnly = await webBackgroundInsteadOfLocal(map)

        // 1. Dated-bundle directory via the backend scan.
        try {
            const res = await fetchMap('/api/maps/latest-pmtiles', { credentials: 'same-origin' })
            if (res.ok) {
                const data = await res.json()
                if (data?.url) pmtilesUrl = data.url
            }
        } catch (e) { /* fall through to legacy probe */ }

        // 2. Legacy fixed-filename probe.
        if (!pmtilesUrl) {
            try {
                const head = await fetchMap('/maps/world.pmtiles', { method: 'HEAD' })
                if (head.ok) pmtilesUrl = '/maps/world.pmtiles'
            } catch (e) { /* ignore network errors */ }
        }

        // 3. Build-time env URL.
        if (!pmtilesUrl) {
            const remote = import.meta.env?.VITE_PROTOMAPS_URL || ''
            if (remote) pmtilesUrl = remote
        }
        // 4. The choice of the operator ("both" when none was made): the file on this box,
        //    else the map file on the internet, which the browser reads in parts.
        pmtilesUrl = webOnly ? null : await backgroundFileFor(pmtilesUrl)

        if (mapRequests.signal.aborted) return
        if (pmtilesUrl) {
            // Bilingual label rendering: local name (always) PLUS user's
            // browser-language translation when it differs. Protomaps v5
            // ships single-label rendering by default; we override the
            // places rules with FlexSymbolizer stacks so cities/regions/
            // countries render two lines — `東京` on top, `Tokyo` below
            // (when the bundle has `name:en` for that feature).
            const browserLang = (navigator.language || 'en').split('-')[0].toLowerCase()
            const flavor = basemaps.namedFlavor('light')

            // Build the base label rules using the LOCAL `name` field (no
            // lang suffix). That gives us a single-line render of the
            // local-language place name everywhere.
            const baseLabelRules = protomaps.labelRules(flavor, '')

            // Override `places` rules with FlexSymbolizer stacks. Other
            // data layers (roads / water / boundaries / etc.) keep the
            // default single-label rendering — bilingualising every road
            // sign would create label clutter at high zoom.
            const labelRules = baseLabelRules.map(rule => {
                if (rule.dataLayer !== 'places') return rule
                const orig = rule.symbolizer
                // Only wrap CenteredTextSymbolizer rules — GroupSymbolizer
                // wraps a circle + offset text and is harder to extend
                // safely. The low-zoom locality dots can stay default;
                // they're already terse.
                if (!(orig instanceof protomaps.CenteredTextSymbolizer)) return rule
                const sharedOpts = rule.__textOpts || {
                    // Reasonable defaults that match Protomaps' light flavor.
                    fill:   '#333',
                    stroke: '#fff',
                    width:  1,
                }
                const primary = new protomaps.CenteredTextSymbolizer({
                    ...sharedOpts,
                    labelProps: ['name'],
                    lineHeight: 1.5,
                    font: '500 12px sans-serif',
                })
                const secondary = new protomaps.CenteredTextSymbolizer({
                    ...sharedOpts,
                    // Only emit if name:lang exists AND differs from local name.
                    // Returning a non-existent prop name short-circuits the
                    // TextAttr.get loop to undefined → symbolizer renders
                    // nothing for that feature.
                    labelProps: (z, f) => {
                        const local = f.props.name
                        const trans = f.props['name:' + browserLang]
                        if (!trans || trans === local) return ['__skip__']
                        return ['name:' + browserLang]
                    },
                    font: '400 10px sans-serif',
                })
                return {
                    ...rule,
                    symbolizer: new protomaps.FlexSymbolizer([primary, secondary]),
                }
            })

            const layer = protomaps.leafletLayer({
                url:        pmtilesUrl,
                paintRules: protomaps.paintRules(flavor),
                labelRules: labelRules,
                lang:       browserLang,
                pane:       'basemapPane',
                attribution: BASEMAP_CREDIT,
            })
            layer.addTo(map)
            console.info('Protomaps basemap loaded from', pmtilesUrl, '(lang:', browserLang + ', bilingual labels)')
        } else if (!webOnly && !(await webBackgroundForMissingLocal(map))) {
            console.info('Protomaps PMTiles not configured — using polygon-only map. '
                + 'Drop a .pmtiles file into D:\\fair-constitution-map-files\\protomaps_pmtiles, '
                + 'place one at public/maps/world.pmtiles, or set VITE_PROTOMAPS_URL in .env.')
        }
    } catch (e) {
        console.warn('Protomaps init failed, falling back to polygon-only map:', e)
    }

    // ── Label registry & redraw system ──────────────────────────────────────
    // P.6.x.2: nameplate-style labels matching the District Mapper. Built as
    // Leaflet divIcon markers wrapping the shared `.jurisdiction-name-label`
    // CSS class (defined in resources/css/app.css). Three toggles drive
    // visibility:
    //   showNames   = master switch (when off, no labels render at all)
    //   showPop     = include population number under the name
    //   showMembers = include direct-child count ("X members" — matches District
    //                 Mapper terminology where each sub-jurisdiction is a
    //                 member of its parent's legislature)
    // Each entry: { lat, lng, p (feature properties) }
    const labelRegistry = []
    let   activeMarkers = []

    function buildLabelHtml(p) {
        // Font weight scales with jurisdiction size — heavier = more important
        // (Earth/USA bold, county/township mid, neighbourhood light). Mirrors
        // the District Mapper's gravity-by-fractional-seats pattern, but
        // population is a stand-in here since the viewer isn't apportionment-
        // aware.
        const pop = Number(p.population) || 0
        const fw  = pop >= 1_000_000_000 ? 800
                  : pop >= 100_000_000   ? 700
                  : pop >=  10_000_000   ? 600
                  : pop >=   1_000_000   ? 500
                  : 400
        let html = `<div class="jurisdiction-name-label" data-size="${pop}" style="font-weight:${fw}">`
                 + `${p.name}`
        if (showPop.value && p.population != null) {
            html += `<br><span class="jurisdiction-pop-label">${formatPop(p.population)}</span>`
        }
        if (showMembers.value && p.child_count != null && p.child_count > 0) {
            const sep = (showPop.value && p.population != null) ? ' · ' : '<br>'
            html += `<span class="jurisdiction-members-label">${sep}${t('c_jurisdictions.show.label_members', { n: localeFmt.number(p.child_count) })}</span>`
        }
        html += `</div>`
        return html
    }

    function redrawLabels() {
        // Tear down all currently rendered label markers first.
        activeMarkers.forEach(m => map.removeLayer(m))
        activeMarkers = []
        // If Names is off, leave them down — clean polygon-only view.
        if (!showNames.value) return
        labelRegistry.forEach(({ lat, lng, p }) => {
            const m = L.marker([lat, lng], {
                icon: L.divIcon({
                    className:  '',
                    html:       buildLabelHtml(p),
                    iconSize:   null,
                    iconAnchor: [0, 0],
                }),
                interactive: false,
                keyboard:    false,
            }).addTo(map)
            activeMarkers.push(m)
        })
    }

    // Re-render whenever any of the three label toggles flips.
    watch([showNames, showPop, showMembers], redrawLabels)

    function registerLabel(lat, lng, p) {
        if (lat == null || lng == null) return
        labelRegistry.push({ lat, lng, p })
        if (!showNames.value) return
        const m = L.marker([lat, lng], {
            icon: L.divIcon({
                className:  '',
                html:       buildLabelHtml(p),
                iconSize:   null,
                iconAnchor: [0, 0],
            }),
            interactive: false,
            keyboard:    false,
        }).addTo(map)
        activeMarkers.push(m)
    }

    // ── Antimeridian wrap helpers ──────────────────────────────────────────
    // Leaflet wraps TileLayers across +/-180° longitude automatically, but
    // vector GeoJSON layers render once at their native coordinates. For
    // Earth-scope viewing centred over the Pacific or Americas, this leaves
    // big empty patches where Russia / NZ / Fiji should appear on the
    // wraparound. We address that by cloning each polygon layer at -360°
    // and +360° longitude and adding the clones as non-interactive
    // companions. Three copies (centre + two wraps) covers any viewport
    // a standard screen can show (max ~1.5× world width).
    function shiftCoords(coords, delta) {
        if (typeof coords[0] === 'number') return [coords[0] + delta, coords[1]]
        return coords.map(c => shiftCoords(c, delta))
    }
    function shiftedGeojson(geojson, delta) {
        if (!geojson || !geojson.features) return null
        return {
            type: 'FeatureCollection',
            features: geojson.features.map(f => ({
                ...f,
                geometry: f.geometry ? {
                    ...f.geometry,
                    coordinates: shiftCoords(f.geometry.coordinates, delta),
                } : null,
            })),
        }
    }
    function addAntimeridianWraps(geojson, style, onEachFeature = null) {
        // When onEachFeature is provided, wrap clones become interactive
        // with the same event handlers as the original — so a click or
        // hover on Russia's Chukotka peninsula appearing on the OPPOSITE
        // side of the map (via wrap clone) behaves identically to clicking
        // it on the native side. Without this the operator had to pan all
        // the way back to find a clickable copy of any antimeridian-
        // spanning jurisdiction.
        for (const dx of [-360, 360]) {
            const shifted = shiftedGeojson(geojson, dx)
            if (shifted && shifted.features.length > 0) {
                L.geoJSON(shifted, {
                    style,
                    interactive: onEachFeature !== null,
                    keyboard:    false,
                    onEachFeature: onEachFeature ?? undefined,
                }).addTo(map)
            }
        }
    }

    // ── Hover state tracker ─────────────────────────────────────────────────
    // Sticky-highlight fix + synchronized cross-clone hover. Each polygon
    // feature can exist as up to 3 visible copies on the map (the native
    // L.geoJSON layer + two ±360° wrap clones for antimeridian wrap).
    // Hovering ANY copy highlights ALL of them so Russia feels like one
    // jurisdiction even when it's rendered on both sides of the Pacific
    // viewport.
    //
    // Implementation: featureLayerRegistry maps p.slug → list of
    // { featureLayer, defaultStyle } entries (one per copy). On mouseover,
    // we look up by slug and setStyle(hoverStyle) on every matching
    // featureLayer; on mouseout we reset every one. The current-hover
    // state tracks which slug is active so we can clear it cleanly when
    // a new mouseover fires (the sticky-highlight fix from before).
    const featureLayerRegistry = new Map()
    placeLayers = featureLayerRegistry
    function registerFeatureLayer(slug, featureLayer, defaultStyle) {
        if (!featureLayerRegistry.has(slug)) featureLayerRegistry.set(slug, [])
        featureLayerRegistry.get(slug).push({ featureLayer, defaultStyle })
    }
    function highlightFeatureBySlug(slug, hoverStyle) {
        const entries = featureLayerRegistry.get(slug) || []
        entries.forEach(({ featureLayer }) => {
            try { featureLayer.setStyle(hoverStyle) } catch (e) {}
        })
    }
    function resetFeatureBySlug(slug) {
        const entries = featureLayerRegistry.get(slug) || []
        entries.forEach(({ featureLayer, defaultStyle }) => {
            try { featureLayer.setStyle(defaultStyle) } catch (e) {}
        })
    }

    let _currentHover = null   // { slug } | null
    function _clearCurrentHover() {
        if (!_currentHover) return
        resetFeatureBySlug(_currentHover.slug)
        _currentHover = null
    }

    // ── Layer helpers ────────────────────────────────────────────────────────
    function addContextLayer(geojson, depth) {
        if (!geojson || geojson.features.length === 0) return

        const styleIdx   = Math.min(depth, contextStyles.length - 1)
        const style      = contextStyles[styleIdx]
        const hoverStyle = contextHoverStyles[styleIdx]
        const labelClass = contextLabelClasses[styleIdx]

        // Shared handler set — used by the native layer AND each wrap
        // clone. Highlight/reset target every copy via the slug registry
        // so hovering Russia's antimeridian-east wrap highlights the
        // native Russia at the same time.
        const bindFeature = (feature, featureLayer) => {
            const p = feature.properties
            registerFeatureLayer(p.slug, featureLayer, style)
            featureLayer.on('mouseover', () => {
                _clearCurrentHover()
                highlightFeatureBySlug(p.slug, hoverStyle)
                _currentHover = { slug: p.slug }
                hoveredFeature.value = { ...p, depth }
            })
            featureLayer.on('mouseout', () => {
                if (_currentHover && _currentHover.slug === p.slug) {
                    _clearCurrentHover()
                }
                if (hoveredFeature.value?.name === p.name) hoveredFeature.value = null
            })
            featureLayer.on('click', () => openMap(p.slug))
        }

        L.geoJSON(geojson, { style, onEachFeature: bindFeature }).addTo(map)
        addAntimeridianWraps(geojson, style, bindFeature)

        // Register labels for the native centroid AND each wrap copy's
        // centroid (centroid_lat fixed, centroid_lng shifted by ±360)
        // so the Names toggle lights up the same jurisdiction's name on
        // every visible copy across the antimeridian.
        geojson.features.forEach(feature => {
            const p = feature.properties
            if (p.centroid_lat == null || p.centroid_lng == null) return
            registerLabel(p.centroid_lat, p.centroid_lng,           p, labelClass)
            registerLabel(p.centroid_lat, p.centroid_lng - 360,     p, labelClass)
            registerLabel(p.centroid_lat, p.centroid_lng + 360,     p, labelClass)
        })
    }

    if (mapRequests.signal.aborted) return

    // ── Data fetch & render ──────────────────────────────────────────────────
    const jurisdictionId  = props.jurisdiction.id
    const hasSiblings     = props.ancestors.length > 0
    const ancestorsToLoad = props.ancestors.filter(a => a.adm_level > 0)

    // A place's siblings are its parent's children, less the place itself. Reading the parent's
    // children layer means every step into a sibling asks for the SAME URL, which the browser
    // already holds from the step before (the layer is cacheable for an hour). The old siblings
    // URL differed for every place, so each step downloaded the same 400 KB world layer again
    // over a slow uplink. The chain is root-first, so a place's parent is the entry before it.
    const chain = props.ancestors
    const siblingsOf = (placeId, parentId) =>
        parentId == null
            ? fetchMap(`/api/jurisdictions/${placeId}/siblings.geojson`).then(r => r.json())
            : fetchMap(`/api/jurisdictions/${parentId}/children.geojson`)
                .then(r => r.json())
                .then(fc => ({
                    ...fc,
                    features: fc.features.filter(f => String(f.properties.id) !== String(placeId)),
                }))
    const parentIdOfAncestor = a => {
        const i = chain.findIndex(x => x.id === a.id)
        return i > 0 ? chain[i - 1].id : null
    }

    try {
        const [selfGeojson, siblingGeojson, ...ancestorGeojsons] = await Promise.all([
            fetchMap(`/api/jurisdictions/${jurisdictionId}/self.geojson`).then(r => r.json()),
            hasSiblings
                ? siblingsOf(jurisdictionId, chain[chain.length - 1].id)
                : Promise.resolve(null),
            ...ancestorsToLoad.map(a => siblingsOf(a.id, parentIdOfAncestor(a))),
        ])

        if (mapRequests.signal.aborted) return
        if (props.hasChildren) {
            const childGeojson = await fetchMap(`/api/jurisdictions/${jurisdictionId}/children.geojson`).then(r => r.json())
            if (mapRequests.signal.aborted) return
            placeRows.value = childGeojson.features
                .filter(f => f.properties?.slug)
                .map(f => ({ id: f.properties.slug, name: f.properties.name, population: f.properties.population, canOpen: true }))

            ancestorsToLoad.forEach((ancestor, i) => {
                addContextLayer(ancestorGeojsons[i], ancestorsToLoad.length - i)
            })
            addContextLayer(siblingGeojson, 0)
            L.geoJSON(selfGeojson, { style: selfOutlineStyle }).addTo(map)
            addAntimeridianWraps(selfGeojson, selfOutlineStyle)

            // Shared handler set — every copy of a child polygon (native
            // + wrap clones) registers under the same slug so hovering
            // any one highlights all visible copies simultaneously.
            const bindChild = (feature, featureLayer) => {
                const p = feature.properties
                registerFeatureLayer(p.slug, featureLayer, childStyle)
                featureLayer.on('mouseover', () => {
                    _clearCurrentHover()
                    highlightFeatureBySlug(p.slug, childHoverStyle)
                    _currentHover = { slug: p.slug }
                    hoveredChild.value = p
                })
                featureLayer.on('mouseout', () => {
                    if (_currentHover && _currentHover.slug === p.slug) {
                        _clearCurrentHover()
                    }
                    if (hoveredChild.value?.name === p.name) hoveredChild.value = null
                })
                featureLayer.on('click', () => openMap(p.slug))
            }

            const childLayer = L.geoJSON(childGeojson, {
                style: childStyle,
                onEachFeature: bindChild,
            }).addTo(map)
            addAntimeridianWraps(childGeojson, childStyle, bindChild)

            // Register labels for each visible copy (native + both wraps)
            // so jurisdiction names appear on whichever side of the
            // antimeridian the operator is viewing.
            childGeojson.features.forEach(feature => {
                const p = feature.properties
                if (p.centroid_lat == null || p.centroid_lng == null) return
                registerLabel(p.centroid_lat, p.centroid_lng,           p, 'jl-child')
                registerLabel(p.centroid_lat, p.centroid_lng - 360,     p, 'jl-child')
                registerLabel(p.centroid_lat, p.centroid_lng + 360,     p, 'jl-child')
            })

            const selfBounds = selfGeojson.features.length > 0
                ? L.geoJSON(selfGeojson).getBounds()
                : null
            const fitTarget = selfBounds || childLayer.getBounds()
            fitInitialMap(fitTarget)

        } else {
            // Leaf: show context + self outline + self label
            ancestorsToLoad.forEach((ancestor, i) => {
                addContextLayer(ancestorGeojsons[i], ancestorsToLoad.length - i)
            })
            addContextLayer(siblingGeojson, 0)

            const selfLayer = L.geoJSON(selfGeojson, { style: leafOutlineStyle }).addTo(map)
            addAntimeridianWraps(selfGeojson, leafOutlineStyle)

            // Self label — works now that selfGeoJson includes centroid_lat/lng
            selfGeojson.features.forEach(feature => {
                const p = feature.properties
                registerLabel(p.centroid_lat, p.centroid_lng, p, 'jl-child')
            })

            if (selfGeojson.features.length > 0) {
                fitInitialMap(selfLayer.getBounds())
            }
        }

        // P.6.x.1: if the operator left the raster toggle on from a prior
        // session, restore the layer now that the map is ready.
        if (showRaster.value) applyRasterOverlay()

    } catch (e) {
        console.error('Failed to load jurisdiction GeoJSON', e)
    } finally {
        loading.value = false
    }
})
</script>

<style>
.app-shell--jurisdiction-map { block-size: 100dvh; }
.jurisdiction-explorer { display: flex; flex: 1; min-block-size: 0; min-inline-size: 0; overflow: hidden; }
.jurisdiction-details { inline-size: 20rem; flex-shrink: 0; min-block-size: 0; overscroll-behavior: contain; }
.jurisdiction-map-panel { flex: 1; min-inline-size: 0; min-block-size: 0; overflow: hidden; }
.jurisdiction-mobile-toolbar { display: none; }
/* The list of places inside, for the read-only modes: beside the map on a wide screen. */
.jurisdiction-places { display: flex; flex-direction: column; flex: 0 0 18rem; min-block-size: 0; min-inline-size: 0; overflow: hidden;
    background: var(--gov-surface); border-inline-start: 1px solid var(--gov-border); }
.jurisdiction-places > * { flex: 1; min-block-size: 0; }
[data-device="tv"] .jurisdiction-places { flex-basis: 28rem; }
@media (max-width: 64rem) {
    /* Below the map where the page is one column. It gives way to the details view. */
    .jurisdiction-places { flex: 0 1 42%; inline-size: 100%; border-inline-start: 0; border-block-start: 1px solid var(--gov-border); }
    .jurisdiction-explorer--details .jurisdiction-places { display: none; }
    .jurisdiction-explorer { flex-direction: column; }
    .jurisdiction-mobile-toolbar { display: flex; flex-shrink: 0; align-items: center; gap: .75rem; padding: .35rem .75rem; border-block-end: 1px solid var(--gov-border); }
    .jurisdiction-mobile-toolbar h1 { flex: 1; min-inline-size: 0; margin: 0; font-size: 1rem; line-height: 1.3; overflow-wrap: anywhere; }
    .jurisdiction-mobile-toolbar button { min-block-size: 44px; flex-shrink: 0; }
    .jurisdiction-details { display: none; inline-size: 100%; border-inline-end: 0; flex: 1; }
    .jurisdiction-details h1 { display: none; }
    .jurisdiction-explorer--details .jurisdiction-details { display: flex; }
    .jurisdiction-explorer--details .jurisdiction-map-panel { display: none; }
    .jurisdiction-map-controls { flex-direction: row; flex-wrap: wrap; justify-content: flex-end; max-inline-size: calc(100% - 4.5rem); inset-block-start: .5rem; inset-inline-end: .5rem; }
    .jurisdiction-map-controls button { min-block-size: 44px; min-inline-size: 44px; }
    #jurisdiction-map .leaflet-control-zoom a { inline-size: 44px; block-size: 44px; line-height: 44px; }
    #jurisdiction-map .leaflet-control-attribution { max-inline-size: calc(100% - 1rem); }
}
/* Phone: the page grows and scrolls, so the map keeps a height at which its zoom buttons, its layer
   buttons and its credit line do not cover each other. */
[data-device="phone"] .app-shell--jurisdiction-map { block-size: auto; min-block-size: 100dvh; }
[data-device="phone"] .jurisdiction-map-panel { flex: 1 0 auto; block-size: max(20rem, 50dvh); }
[data-device="phone"] .jurisdiction-places { flex: 0 0 auto; max-block-size: 26rem; }
/* ── Ocean background ── */
#jurisdiction-map.leaflet-container {
    background: #a8c8e8 !important;
}

/*
 * Strip Leaflet's default tooltip chrome (white box, border, shadow).
 * All permanent map labels use className: 'jl-bare' on the tooltip wrapper.
 * Actual font/color styling lives on the <span> inside via jl-child / jl-d* classes.
 */
.leaflet-tooltip.jl-bare {
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
    padding: 0 !important;
    border-radius: 0 !important;
    margin: 0 !important;
}
.leaflet-tooltip.jl-bare::before {
    display: none !important;
}

/* ── Children / self on leaf (green polygons — white text with shadow) ── */
.jl-child {
    font-weight: 700;
    font-size: 11px;
    color: white;
    text-shadow: 0 1px 3px rgba(0,0,0,0.9), 0 0 8px rgba(0,0,0,0.6);
    white-space: nowrap;
    pointer-events: none;
    line-height: 1.4;
    text-align: center;
}

/* ── Siblings / depth-0 (medium gray — dark text) ── */
.jl-d0 {
    font-weight: 600;
    font-size: 10px;
    color: #0f172a;
    white-space: nowrap;
    pointer-events: none;
    line-height: 1.4;
    text-align: center;
}

/* ── Uncle / depth-1 (light gray — dark italic) ── */
.jl-d1 {
    font-weight: 400;
    font-size: 9px;
    font-style: italic;
    color: #1e293b;
    white-space: nowrap;
    pointer-events: none;
    line-height: 1.4;
    text-align: center;
}

/* ── Granduncle / depth-2 (very light gray — muted italic) ── */
.jl-d2 {
    font-weight: 400;
    font-size: 8px;
    font-style: italic;
    color: #334155;
    white-space: nowrap;
    pointer-events: none;
    line-height: 1.4;
    text-align: center;
}
</style>
