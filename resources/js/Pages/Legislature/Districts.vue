<template>
        <Head :title="t('c_legislature_pages.districts.head_title', 'District map')" />
        <div
            v-if="setup_mode"
            class="shrink-0 bg-blue-900/40 border-b border-blue-700 px-4 py-2 flex items-center justify-between gap-3 text-sm"
        >
            <div class="text-blue-100">
                <span class="font-semibold">{{ t('c_legislature_pages.districts.setup_step', 'Setup · Step 3 of 5 ·') }}</span>
                {{ active_map && active_map.status === 'active'
                    ? t('c_legislature_pages.districts.setup_activated', 'District map activated — you can return to the wizard to continue.')
                    : t('c_legislature_pages.districts.setup_build', 'Build or auto-seed districts for this legislature, then activate a map to continue.') }}
            </div>
            <button
                type="button"
                @click="returnToSetup"
                class="bg-blue-600 hover:bg-blue-500 text-white px-3 py-1 rounded-md font-semibold transition-colors shrink-0"
            >
                {{ active_map && active_map.status === 'active' ? t('c_legislature_pages.districts.back_to_setup', '← Back to Setup') : t('c_legislature_pages.districts.return_to_setup', '← Return to Setup') }}
            </button>
        </div>
        <div class="lm-split flex flex-1 min-h-0 overflow-hidden" :class="{ 'lm-split--readonly': !hasEditors }">

            <!-- ══ Left panel ══════════════════════════════════════════════ -->
            <!-- max-w-96 prevents content overflow from bleeding onto the map -->
            <aside v-if="hasEditors" class="lm-sidebar w-96 max-w-96 shrink-0 bg-gray-900 border-e border-gray-800 flex flex-col overflow-hidden">

                <!-- Header -->
                <div class="px-4 py-3 border-b border-gray-800 shrink-0">
                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-xs text-gray-300 mb-0.5">{{ $t('places.legislative_maps') }} · {{ $t('places.district_map') }}</div>
                            <h1 class="text-base font-bold text-white leading-tight truncate">{{ scope.name }}</h1>
                        </div>
                        <div class="text-end shrink-0">
                            <div class="text-xs text-gray-300 leading-tight">{{ t('c_legislature_pages.districts.legislature_seats', 'Legislature Seats') }}</div>
                            <div class="text-base font-bold text-emerald-400">{{ localeFmt.number(legislatureSeats) }}</div>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-3 mt-2 text-xs text-blue-200">
                        <a v-if="scope.slug" :href="`/jurisdictions/${scope.slug}`" class="text-blue-200 hover:text-white">{{ $t('places.open_place', { name: scope.name }) }}</a>
                        <a v-if="scope.slug" :href="`/jurisdictions?parent=${encodeURIComponent(scope.slug)}`" class="text-blue-200 hover:text-white">{{ $t('places.places_inside') }}</a>
                        <a href="/jurisdictions" class="text-blue-200 hover:text-white">{{ $t('places.browse_world') }}</a>
                    </div>
                    <!-- Cross-navigation to this legislature's Type B panels map —
                         only at the root scope (where the breadcrumb is absent) and
                         only for a non-leaf jurisdiction (operator 2026-09-05). -->
                    <a v-if="isRootScope && hasChildren"
                       :href="`/legislatures/${legislature.slug ?? legislature.id}/panels`"
                       class="block w-full text-center text-xs font-medium px-3 py-2 rounded mt-2
                              bg-indigo-800 hover:bg-indigo-700 text-indigo-100 transition-colors">
                        {{ t('c_legislature_pages.districts.view_panels', 'View Legislative Panels →') }}
                    </a>
                    <!-- Breadcrumb (scope trail) — only when drilled BELOW root; the
                         root scope shows the cross-nav button instead. Sits directly
                         under the legislature name (operator 2026-09-05). -->
                    <div v-if="ancestors.length > 1" class="mt-2 text-xs text-gray-400 flex flex-wrap gap-1 items-center">
                        <template v-for="(anc, i) in ancestors" :key="anc.id">
                            <a v-if="i < ancestors.length - 1"
                               @click.prevent="drillTo(anc.id)" href="#"
                               class="text-blue-200 hover:text-white transition-colors cursor-pointer">{{ anc.name }}</a>
                            <span v-else class="text-gray-200 font-medium">{{ anc.name }}</span>
                            <span v-if="i < ancestors.length - 1" class="text-gray-300">›</span>
                        </template>
                    </div>
                    <!-- FE-C2 — seated chamber: reverse link into the
                         legislature-home surface. -->
                    <a v-if="legislature.chamber_seated"
                       :href="`/legislatures/${legislature.id}/chamber`"
                       class="inline-block mt-1.5 text-xs font-medium text-amber-300 hover:text-amber-200 transition-colors">
                        {{ t('c_legislature_pages.districts.chamber_link', 'Chamber →') }}
                    </a>
                </div>

                <!-- Stats: Constituent Jurisdictions · Seats (this scope) · Districts
                     (operator 2026-09-05). Root Seats moved to the corner label
                     "Total District Seats"; the "seats to assign / quota" line is
                     compressed into the Seats badge here. -->
                <div class="px-3 py-2 border-b border-gray-800 grid grid-cols-3 gap-1.5 text-center shrink-0">
                    <div class="bg-gray-800 rounded p-1.5">
                        <div class="text-xs text-gray-300">{{ t('c_legislature_pages.districts.stat_constituents', 'Constituents') }}</div>
                        <div class="text-sm font-semibold text-white">{{ childrenRef.length }}</div>
                    </div>
                    <div class="bg-gray-800 rounded p-1.5">
                        <div class="text-xs text-gray-300">{{ t('c_legislature_pages.districts.stat_seats', 'Seats') }}</div>
                        <div class="text-sm font-semibold text-emerald-400">{{ localeFmt.number(scope_seats) }}</div>
                    </div>
                    <div class="bg-gray-800 rounded p-1.5">
                        <div class="text-xs text-gray-300">{{ t('c_legislature_pages.districts.stat_districts', 'Districts') }}</div>
                        <div class="text-sm font-semibold text-white">{{ districtsRef.length }}</div>
                    </div>
                </div>

                <!-- Map selector bar -->
                <div class="px-3 py-2 border-b border-gray-800 shrink-0 relative">
                    <div class="flex items-center gap-1.5">
                        <span class="text-[10px] text-gray-300 uppercase tracking-wide shrink-0">{{ t('c_legislature_pages.districts.map_label', 'Map:') }}</span>
                        <!-- Dropdown trigger -->
                        <button @click="mapSelectorOpen = !mapSelectorOpen; newMapFormOpen = false"
                                class="flex-1 flex items-center justify-between gap-1.5 px-2 py-1 rounded text-xs bg-gray-800 border transition-colors min-w-0"
                                :class="mapSelectorOpen ? 'border-indigo-600 text-white' : 'border-gray-700 text-gray-200 hover:border-gray-500'">
                            <span class="truncate">{{ props.active_map?.name ?? '—' }}</span>
                            <span class="shrink-0 text-[10px] px-1 rounded"
                                  :class="props.active_map?.status === 'active'   ? 'text-emerald-400' :
                                          props.active_map?.status === 'archived' ? 'text-gray-300'    :
                                                                                    'text-amber-400'">
                                {{ props.active_map?.status ?? '' }}
                            </span>
                            <span class="text-gray-300 shrink-0 text-[10px]">▾</span>
                        </button>
                        <!-- Activate (draft only) -->
                        <button v-if="props.active_map?.status === 'draft'"
                                @click="activateCurrentMap"
                                :title="t('c_legislature_pages.districts.activate_title', 'Activate as official apportionment')"
                                class="px-1.5 py-1 rounded text-xs border bg-amber-900 border-amber-700 text-amber-300 hover:bg-amber-800 transition-colors shrink-0">
                            ⚡
                        </button>
                        <!-- New map -->
                        <button @click="newMapFormOpen = !newMapFormOpen; mapSelectorOpen = false"
                                :disabled="creatingMap"
                                :title="t('c_legislature_pages.districts.new_map_title', 'Create a new district map')"
                                class="px-1.5 py-1 rounded text-xs border transition-colors shrink-0"
                                :class="creatingMap ? 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed' : 'bg-gray-800 border-gray-700 text-gray-400 hover:text-emerald-400 hover:border-emerald-700'">
                            +
                        </button>
                    </div>

                    <!-- Map dropdown list -->
                    <div v-if="mapSelectorOpen"
                         class="absolute inset-x-3 top-full mt-1 z-50 bg-gray-900 border border-gray-700 rounded shadow-xl overflow-hidden">
                        <template v-for="m in props.maps" :key="m.id">
                            <!-- Delete confirmation row -->
                            <div v-if="deletingMapId === m.id"
                                 class="flex items-center gap-1.5 px-3 py-2 bg-red-950 border-b border-red-900">
                                <span class="flex-1 text-xs text-red-300 truncate">{{ t('c_legislature_pages.districts.delete_confirm', { name: m.name }) }}</span>
                                <button @click.stop="confirmDeleteMap(m.id)"
                                        class="px-2 py-0.5 rounded text-[10px] bg-red-700 border border-red-600 text-white hover:bg-red-600 shrink-0">
                                    {{ t('c_legislature_pages.districts.delete', 'Delete') }}
                                </button>
                                <button @click.stop="deletingMapId = null"
                                        class="px-2 py-0.5 rounded text-[10px] bg-gray-800 border border-gray-700 text-gray-400 hover:text-white shrink-0">
                                    {{ t('c_legislature_pages.districts.cancel', 'Cancel') }}
                                </button>
                            </div>
                            <!-- Rename row -->
                            <div v-else-if="renamingMapId === m.id"
                                 class="flex items-center gap-1.5 px-3 py-2 bg-gray-800 border-b border-gray-700">
                                <input id="map-rename-input" v-model="renameValue" :aria-label="t('c_legislature_pages.districts.rename_aria', 'Rename district map')"
                                       @keyup.enter="submitRename(m.id)"
                                       @keyup.escape="cancelRename"
                                       class="flex-1 px-1.5 py-0.5 rounded text-xs bg-gray-700 border border-gray-600 text-gray-200 focus:outline-none focus:border-indigo-500 min-w-0" />
                                <button @click.stop="submitRename(m.id)"
                                        :disabled="!renameValue.trim()"
                                        class="px-2 py-0.5 rounded text-[10px] border shrink-0 transition-colors"
                                        :class="renameValue.trim() ? 'bg-indigo-700 border-indigo-600 text-white hover:bg-indigo-600' : 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'">
                                    {{ t('c_legislature_pages.districts.save', 'Save') }}
                                </button>
                                <button @click.stop="cancelRename"
                                        class="px-2 py-0.5 rounded text-[10px] bg-gray-800 border border-gray-700 text-gray-400 hover:text-white shrink-0">
                                    ✕
                                </button>
                            </div>
                            <!-- Normal row -->
                            <div v-else
                                 class="flex items-center gap-2 px-3 py-2 text-xs transition-colors group"
                                 :class="m.id === props.active_map?.id
                                     ? 'bg-gray-700 text-white'
                                     : 'text-gray-300 hover:bg-gray-800 hover:text-white'">
                                <span @click="switchMap(m.id)" class="flex-1 truncate cursor-pointer">{{ m.name }}</span>
                                <span class="shrink-0 text-[10px]"
                                      :class="m.status === 'active' ? 'text-emerald-400' : m.status === 'archived' ? 'text-gray-300' : 'text-amber-400'">
                                    {{ m.status }}
                                </span>
                                <span class="shrink-0 text-gray-300 tabular-nums">{{ m.district_count ?? 0 }}d</span>
                                <span v-if="countFlags(m.flags) > 0" class="shrink-0 text-red-400 text-[10px]">
                                    ⛔{{ countFlags(m.flags) }}
                                </span>
                                <!-- Rename + copy + delete buttons (visible on hover) -->
                                <span class="shrink-0 flex items-center gap-0.5 opacity-60 group-hover:opacity-100 transition-opacity">
                                    <button @click.stop="startRename(m)"
                                            :title="t('c_legislature_pages.districts.rename_title', 'Rename')"
                                            class="px-1 py-0.5 rounded text-[10px] text-gray-400 hover:text-white hover:bg-gray-600 transition-colors">
                                        ✎
                                    </button>
                                    <button @click.stop="duplicateMap(m.id)"
                                            :title="t('c_legislature_pages.districts.duplicate_title', 'Duplicate')"
                                            :disabled="copyingMapId === m.id"
                                            class="px-1 py-0.5 rounded text-[10px] transition-colors"
                                            :class="copyingMapId === m.id
                                                ? 'text-gray-300 cursor-wait'
                                                : 'text-gray-400 hover:text-sky-400 hover:bg-gray-600'">
                                        ⎘
                                    </button>
                                    <button @click.stop="deletingMapId = m.id"
                                            :title="t('c_legislature_pages.districts.delete_title', 'Delete')"
                                            :disabled="m.status === 'active'"
                                            class="px-1 py-0.5 rounded text-[10px] transition-colors"
                                            :class="m.status === 'active'
                                                ? 'text-gray-700 cursor-not-allowed'
                                                : 'text-gray-400 hover:text-red-400 hover:bg-gray-600'">
                                        🗑
                                    </button>
                                </span>
                            </div>
                        </template>
                        <div v-if="props.maps.length === 0"
                             class="px-3 py-2 text-xs text-gray-300 italic">{{ t('c_legislature_pages.districts.no_maps', 'No maps yet') }}</div>
                    </div>

                    <!-- New map inline form -->
                    <div v-if="newMapFormOpen" class="mt-2 flex items-center gap-1.5">
                        <input v-model="newMapName" :aria-label="t('c_legislature_pages.districts.new_map_aria', 'New map name')"
                               @keyup.enter="submitNewMap"
                               @keyup.escape="if (!creatingMap) { newMapFormOpen = false; newMapName = '' }"
                               :disabled="creatingMap"
                               :placeholder="t('c_legislature_pages.districts.map_name_placeholder', 'Map name…')"
                               class="flex-1 px-2 py-1 rounded text-xs bg-gray-800 border border-gray-600 text-gray-200 placeholder-gray-600 focus:outline-none focus:border-emerald-600 min-w-0 disabled:opacity-50 disabled:cursor-not-allowed" />
                        <button @click="submitNewMap"
                                :disabled="!newMapName.trim() || creatingMap"
                                class="px-2 py-1 rounded text-xs border transition-colors shrink-0 flex items-center gap-1"
                                :class="newMapName.trim() && !creatingMap
                                    ? 'bg-emerald-700 border-emerald-600 text-white hover:bg-emerald-600'
                                    : 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'">
                            <span v-if="creatingMap"
                                  class="inline-block w-2.5 h-2.5 rounded-full border border-emerald-400 border-t-transparent animate-spin shrink-0"></span>
                            {{ creatingMap ? t('c_legislature_pages.districts.creating', 'Creating…') : t('c_legislature_pages.districts.create', 'Create') }}
                        </button>
                        <button @click="if (!creatingMap) { newMapFormOpen = false; newMapName = '' }"
                                :disabled="creatingMap"
                                class="px-1.5 py-1 rounded text-xs border bg-gray-800 border-gray-700 transition-colors shrink-0"
                                :class="creatingMap ? 'text-gray-300 cursor-not-allowed' : 'text-gray-400 hover:text-white'">
                            ✕
                        </button>
                    </div>
                </div>

                <!-- ── Districts ─────────────────────────────────────── -->
                <div class="lm-sidebar-body flex-1 min-h-0 flex flex-col overflow-x-hidden overflow-y-auto">

                    <!-- Persistent mass-job progress banner (survives page navigation) -->
                    <div v-if="massJobRunning"
                         class="shrink-0 px-3 py-2 bg-indigo-950 border-b border-indigo-800 flex flex-col gap-2">

                        <!-- ─── Mass operation section ──────────────────────────────────
                             The actual sweep/autoseed the operator kicked off; shows
                             scope-level + phase-level progress + halt control.
                             (Background recolor was retired — colors are now computed
                             inline from district_number + scope by the server, no job.) -->
                        <div v-if="massProgress"
                             class="flex flex-col gap-1 px-2 py-1.5 rounded bg-indigo-900/60 border border-indigo-700/60">
                            <div class="flex items-start gap-2">
                                <span class="mt-1 inline-block w-2 h-2 rounded-full bg-indigo-400 animate-ping shrink-0"></span>
                                <div class="flex-1 min-w-0">
                                    <div class="text-[11px] font-semibold text-indigo-200">
                                        {{ massProgress.current_scope ? t('c_legislature_pages.districts.autoseed_scope', { scope: massProgress.current_scope }) : t('c_legislature_pages.districts.autoseed_queued', 'Autoseed (queued)') }}
                                    </div>
                                    <div v-if="massProgress.phase_label"
                                         class="text-[10px] text-indigo-300 leading-tight break-words">
                                        {{ massProgress.phase_label }}
                                    </div>
                                </div>
                                <div class="flex flex-col items-end shrink-0 gap-0.5">
                                    <span v-if="massProgress.total > 0"
                                          class="text-[10px] text-indigo-400 tabular-nums">
                                        {{ t('c_legislature_pages.districts.scope_progress', { current: Math.min(massProgress.completed + 1, massProgress.total), total: massProgress.total }) }}
                                    </span>
                                    <span v-if="massScopeElapsed"
                                          class="text-[10px] text-indigo-400 tabular-nums">{{ t('c_legislature_pages.districts.on_scope', { elapsed: massScopeElapsed }) }}</span>
                                </div>
                            </div>
                            <!-- Scope-level progress bar (only meaningful for multi-scope sweeps) -->
                            <div v-if="massProgress.total > 1"
                                 class="h-1 rounded-full bg-indigo-950 overflow-hidden">
                                <div class="h-full bg-indigo-400 transition-all duration-300"
                                     :style="{ width: ((massProgress.completed / massProgress.total) * 100) + '%' }"></div>
                            </div>
                            <!-- Sub-phase progress bar (e.g., district N of M within a scope) -->
                            <div v-if="massProgress.phase_total > 0 && massProgress.phase_current > 0"
                                 class="h-0.5 rounded-full bg-indigo-950/80 overflow-hidden">
                                <div class="h-full bg-indigo-300 transition-all duration-300"
                                     :style="{ width: ((massProgress.phase_current / massProgress.phase_total) * 100) + '%' }"></div>
                            </div>
                            <!-- Halt control. Hide once already halting/halted. -->
                            <div v-if="massProgress.phase !== 'halting' && massProgress.phase !== 'halted'"
                                 class="flex items-center gap-2 mt-0.5">
                                <button type="button"
                                        @click="haltMassOperation"
                                        :disabled="haltRequesting"
                                        class="px-2 py-0.5 rounded text-[10px] border bg-red-900/60 border-red-700 text-red-200
                                               hover:bg-red-800 hover:border-red-600 disabled:opacity-50 disabled:cursor-not-allowed
                                               transition-colors">
                                    {{ haltRequesting ? t('c_legislature_pages.districts.halting', 'Halting…') : t('c_legislature_pages.districts.halt_autoseed', 'Halt autoseed') }}
                                </button>
                                <span class="text-[10px] text-indigo-500 italic">{{ t('c_legislature_pages.districts.halt_note', 'stops after current scope commits') }}</span>
                            </div>
                            <div v-if="massProgress.phase === 'halting'"
                                 class="text-[10px] text-amber-300 italic">
                                {{ t('c_legislature_pages.districts.halt_requested', 'Halt requested — finishing current scope, then stopping…') }}
                            </div>
                            <div v-if="massProgress.phase === 'halted'"
                                 class="text-[10px] text-amber-400 italic">
                                {{ t('c_legislature_pages.districts.halted', 'Halted by operator. Already-committed scopes preserved.') }}
                            </div>
                        </div>

                        <!-- Fallback when mass_progress cache key isn't populated yet
                             (e.g., between dispatch and first poll) -->
                        <div v-if="!massProgress"
                             class="flex items-center gap-2 px-2 py-1.5 rounded bg-indigo-900/60 border border-indigo-700/60">
                            <span class="inline-block w-2 h-2 rounded-full bg-indigo-400 animate-ping shrink-0"></span>
                            <span class="text-[11px] text-indigo-300 italic">{{ t('c_legislature_pages.districts.mass_waiting', 'Mass operation in progress — waiting for first progress update…') }}</span>
                        </div>
                    </div>

                    <!-- Map Quality + Constitutional Flags — unified panel.
                         Also shown when `optimalLabel` exists even with zero
                         districts: the Uniform Political Diversity "Optimal" is
                         derived from the scope's seat budget + child
                         apportionment (optimalConfig), so it's known before any
                         district is drawn. The district-derived sections inside
                         degrade gracefully ("— not yet computed" / hidden). -->
                    <!-- Map Quality moved OUT of the sidebar (operator item 4,
                         2026-08-28): the stats strip lives in the header's empty
                         middle and the full panel FLOATS over the map — the
                         sidebar keeps only the picker, autoseed/clear and the
                         district tools. Mobile-first: the strip is a compact
                         pill bottom-right (above the Menu bar), the panel is
                         near-full-width. md+: pill and panel sit at the map's
                         BOTTOM-RIGHT (above the dock) — the floating header's
                         middle now carries the jurisdiction chain, and a top-
                         centred pill covered its chips (operator 2026-09-10:
                         "the map quality is in the way of the bread crumbs"). -->
                    <Teleport to="body">
                    <template v-if="(props.stats && (districtsRef.length > 0 || (props.stats.population_equality?.district_count ?? 0) > 0)) || hasAnyFlag || optimalLabel">
                        <button @click="statsPanelCollapsed = !statsPanelCollapsed"
                                class="fixed z-[1100] flex items-center gap-2 rounded border bg-gray-900/95 px-2.5 py-1 text-[11px] shadow-lg backdrop-blur select-none
                                       focus-visible:outline-[3px] focus-visible:-outline-offset-[3px] focus-visible:outline-amber-400
                                       bottom-20 end-2
                                       md:bottom-36 md:end-3"
                                :class="hardFlagCount > 0 ? 'border-red-800' : hasAnyFlag ? 'border-amber-800' : 'border-cyan-900'">
                            <span class="font-semibold text-cyan-400 uppercase tracking-wide">{{ t('c_legislature_pages.districts.map_quality', 'Map Quality') }}</span>
                            <span v-if="hardFlagCount > 0" class="text-red-400">⛔ {{ hardFlagCount }}</span>
                            <span v-else-if="hasAnyFlag" class="text-amber-400">⚠</span>
                            <span v-else class="text-emerald-400">✓</span>
                            <span v-if="props.stats?.population_equality?.avg_deviation_pct !== undefined"
                                  class="text-gray-400 hidden md:inline">
                                {{ t('c_legislature_pages.districts.pill_eq', { pct: fixedText(Number(props.stats.population_equality.avg_deviation_pct), 1) }) }}
                            </span>
                            <span v-if="props.stats?.contiguity" class="text-gray-400 hidden md:inline">
                                {{ t('c_legislature_pages.districts.pill_contig', { a: props.stats.contiguity.contiguous_count, b: props.stats.contiguity.contiguous_count + props.stats.contiguity.non_contiguous_count }) }}
                            </span>
                            <span class="text-gray-300 transition-transform" :class="statsPanelCollapsed ? '' : 'rotate-90 rtl:-rotate-90'">›</span>
                        </button>
                        <div v-if="!statsPanelCollapsed"
                             class="fixed z-[1100] rounded border bg-gray-900/95 shadow-2xl backdrop-blur
                                    bottom-28 start-2 end-2
                                    md:bottom-44 md:start-auto md:end-3 md:w-[400px]"
                             :class="hardFlagCount > 0 ? 'border-red-800' : hasAnyFlag ? 'border-amber-800' : 'border-cyan-900'">
                            <div class="flex items-center justify-between px-3 py-1.5 border-b border-gray-800">
                                <span class="text-xs font-semibold text-cyan-400 uppercase tracking-wide">{{ t('c_legislature_pages.districts.map_quality', 'Map Quality') }}</span>
                                <button @click="statsPanelCollapsed = true"
                                        class="px-1 text-xs text-gray-300 hover:text-white">✕</button>
                            </div>
                        <div class="px-3 py-2 space-y-2.5 text-xs max-h-[50vh] md:max-h-[65vh] overflow-y-auto">

                            <!-- ── Constitutional Flags (inline, shown when any exist) ── -->
                            <div v-if="hasAnyFlag" class="pb-2 border-b border-gray-800">
                                <div class="text-[10px] uppercase font-semibold mb-1"
                                     :class="hardFlagCount > 0 ? 'text-red-400' : 'text-amber-400'">
                                    {{ t('c_legislature_pages.districts.constitutional_flags', 'Constitutional Flags') }}
                                    <span class="text-gray-300 normal-case font-normal ms-1">
                                        {{ t('c_legislature_pages.districts.issue_count', { count: (props.flags.cap ? 1 : 0) + (props.flags.floor_exceptions?.length ?? 0) + (props.flags.ceiling_exceptions?.length ?? 0) + (props.flags.deep_overages?.length ?? 0) + (props.flags.incomplete_scopes?.length ?? 0) }) }}
                                    </span>
                                </div>
                                <div class="space-y-1">
                                    <div v-if="props.flags.cap" class="flex items-start gap-2 text-red-400">
                                        <span class="shrink-0">⛔</span>
                                        <span>
                                            {{ props.flags.cap.delta > 0 ? t('c_legislature_pages.districts.overcount', 'Overcount') : t('c_legislature_pages.districts.undercount', 'Undercount') }}:
                                            {{ localeFmt.number(props.flags.cap.total) }} / {{ localeFmt.number(props.flags.cap.max) }} {{ t('c_legislature_pages.districts.seats_word', 'seats') }}
                                            ({{ props.flags.cap.delta > 0 ? '+' : '' }}{{ props.flags.cap.delta }})
                                        </span>
                                    </div>
                                    <div v-for="ov in (props.flags.deep_overages ?? [])" :key="'do-' + ov.scope_id"
                                         class="flex items-start gap-2 text-red-400">
                                        <span class="shrink-0">⛔</span>
                                        <span>
                                            <a @click.prevent="drillTo(ov.scope_id)" href="#" class="underline hover:text-red-300 cursor-pointer">{{ ov.scope_name }}</a>:
                                            {{ t('c_legislature_pages.districts.deep_overage', { actual: ov.actual, count: ov.actual, budget: ov.budget, delta: (ov.delta > 0 ? '+' : '') + ov.delta }) }}
                                        </span>
                                    </div>
                                    <div v-for="sc in (props.flags.incomplete_scopes ?? [])" :key="'is-' + sc.scope_id"
                                         class="flex items-start gap-2 text-red-400">
                                        <span class="shrink-0">⛔</span>
                                        <span>
                                            <a @click.prevent="drillTo(sc.scope_id)" href="#" class="underline hover:text-red-300 cursor-pointer">{{ sc.scope_name }}</a>:
                                            {{ t('c_legislature_pages.districts.unassigned_n', { n: sc.unassigned_count }, sc.unassigned_count) }}
                                        </span>
                                    </div>
                                    <div v-if="(props.flags.floor_exceptions ?? []).length > 0"
                                         class="flex items-start gap-2 text-amber-400">
                                        <span class="shrink-0">ℹ</span>
                                        <span>{{ t('c_legislature_pages.districts.floor_exc_n', { n: props.flags.floor_exceptions.length, floor: FLOOR_OVERRIDE }, props.flags.floor_exceptions.length) }}</span>
                                    </div>
                                    <!-- THE LEGISLATURE CEILING EXCEPTION (2026-08-28): lawful
                                         bonus seats — informational, like floor exceptions. -->
                                    <div v-for="ce in (props.flags.ceiling_exceptions ?? [])"
                                         :key="'ce-' + (ce.scope_id ?? ce.district_id)"
                                         class="flex items-start gap-2 text-amber-400">
                                        <span class="shrink-0">ℹ</span>
                                        <span>
                                            {{ t('c_legislature_pages.districts.ceiling_exception', 'Ceiling exception —') }}
                                            <template v-if="ce.scope_id">
                                                <a @click.prevent="drillTo(ce.scope_id)" href="#" class="underline hover:text-amber-300 cursor-pointer">{{ ce.scope_name }}</a>:
                                            </template>
                                            <template v-else>{{ ce.district_name || t('c_legislature_pages.districts.district_fallback', 'district') }}:</template>
                                            {{ t('c_legislature_pages.districts.bonus_n', { n: ce.bonus }, ce.bonus) }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- ── 1. Community Integrity ── -->
                            <div>
                                <div class="relative group inline-flex items-center gap-1 mb-0.5">
                                    <span class="text-gray-300 text-[10px] uppercase font-semibold">{{ t('c_legislature_pages.districts.community_integrity', 'Community Integrity') }}</span>
                                    <HelpBox mark-class="text-gray-300 text-[9px] ms-0.5" box-class="pointer-events-none absolute start-0 top-full mt-0.5 z-50 w-56 rounded bg-gray-700 border border-gray-600 p-1.5 text-[10px] text-gray-300 leading-snug shadow-lg">
                                        {{ t('c_legislature_pages.districts.community_integrity_tip', 'Districts drawn along pre-existing administrative boundaries help preserve community integrity. Manual line-drawing is only needed when a jurisdiction has more seats than the constitutional ceiling allows and has no child subdivisions. In all other cases, sub-districts can be created along existing administrative borders.') }}
                                    </HelpBox>
                                </div>
                                <div v-if="props.stats?.community_integrity" class="space-y-0.5">
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-emerald-400">&#9632;</span>
                                        <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.intact', 'Intact:') }}</span>
                                        <span class="text-gray-200">
                                            {{ props.stats.community_integrity.good_count }}
                                            ({{ pct(props.stats.community_integrity.good_count, props.stats.community_integrity.total_count) }})
                                        </span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.community_integrity.good_population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                            ({{ pct(props.stats.community_integrity.good_population, props.stats.community_integrity.total_population) }})
                                        </span>
                                    </div>
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-amber-400">&#9632;</span>
                                        <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.segmented', 'Segmented:') }}</span>
                                        <span class="text-gray-200">
                                            {{ props.stats.community_integrity.total_count - props.stats.community_integrity.good_count }}
                                            ({{ pct(props.stats.community_integrity.total_count - props.stats.community_integrity.good_count, props.stats.community_integrity.total_count) }})
                                        </span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.community_integrity.total_population - props.stats.community_integrity.good_population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                            ({{ pct(props.stats.community_integrity.total_population - props.stats.community_integrity.good_population, props.stats.community_integrity.total_population) }})
                                        </span>
                                    </div>
                                </div>
                                <span v-else class="text-gray-300 text-[10px]">{{ t('c_legislature_pages.districts.not_yet_computed', '— not yet computed') }}</span>
                            </div>

                            <!-- ── 2. Constitutional Contiguity ── -->
                            <div>
                                <div class="relative group inline-flex items-center gap-1 mb-0.5">
                                    <span class="text-gray-300 text-[10px] uppercase font-semibold">{{ t('c_legislature_pages.districts.constitutional_contiguity', 'Constitutional Contiguity') }}</span>
                                    <HelpBox mark-class="text-gray-300 text-[9px] ms-0.5" box-class="pointer-events-none absolute start-0 top-full mt-0.5 z-50 w-56 rounded bg-gray-700 border border-gray-600 p-1.5 text-[10px] text-gray-300 leading-snug shadow-lg">
                                        {{ t('c_legislature_pages.districts.contiguity_tip', 'Contiguity is considered broken only when it was achievable in the first place. Geographic impossibilities are exempt. These include island jurisdictions with no land border to any sibling, members completely surrounded by jurisdictions too large to combine without breaching the constitutional ceiling, and single-member districts, which are never constitutionally incongruous. The same applies to similarly isolated clusters that cannot reach the constitutional floor.') }}
                                    </HelpBox>
                                </div>
                                <div v-if="props.stats?.contiguity" class="space-y-0.5">
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-emerald-400">&#9632;</span>
                                        <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.contiguous', 'Contiguous:') }}</span>
                                        <span class="text-gray-200">
                                            {{ props.stats.contiguity.contiguous_count }}
                                            ({{ pct(props.stats.contiguity.contiguous_count, props.stats.contiguity.checked_count) }})
                                        </span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.contiguity.contiguous_pop) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                            ({{ pct(props.stats.contiguity.contiguous_pop, props.stats.contiguity.contiguous_pop + props.stats.contiguity.non_contiguous_pop + props.stats.contiguity.unchecked_pop) }})
                                        </span>
                                    </div>
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-red-400">&#9632;</span>
                                        <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.non_contiguous', 'Non-contiguous:') }}</span>
                                        <span class="text-gray-200">
                                            {{ props.stats.contiguity.non_contiguous_count }}
                                            ({{ pct(props.stats.contiguity.non_contiguous_count, props.stats.contiguity.checked_count) }})
                                        </span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.contiguity.non_contiguous_pop) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                            ({{ pct(props.stats.contiguity.non_contiguous_pop, props.stats.contiguity.contiguous_pop + props.stats.contiguity.non_contiguous_pop + props.stats.contiguity.unchecked_pop) }})
                                        </span>
                                    </div>
                                    <div v-if="props.stats.contiguity.unchecked_count > 0" class="flex items-baseline gap-1">
                                        <span class="text-gray-300">&#9632;</span>
                                        <span class="text-gray-300 whitespace-nowrap">{{ t('c_legislature_pages.districts.not_computed', 'Not computed:') }}</span>
                                        <span class="text-gray-300">
                                            {{ props.stats.contiguity.unchecked_count }}
                                            ({{ pct(props.stats.contiguity.unchecked_count, props.stats.contiguity.checked_count) }})
                                        </span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.contiguity.unchecked_pop) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                        </span>
                                    </div>
                                </div>
                                <span v-else class="text-gray-300 text-[10px]">{{ t('c_legislature_pages.districts.not_yet_computed', '— not yet computed') }}</span>
                            </div>

                            <!-- ── 3. Population Equality ── -->
                            <div v-if="props.stats?.population_equality">
                                <div class="relative group flex items-baseline justify-between gap-2 mb-1">
                                    <div class="inline-flex items-center gap-1">
                                        <span class="text-gray-300 text-[10px] uppercase font-semibold">{{ t('c_legislature_pages.districts.population_equality', 'Population Equality') }}</span>
                                        <span class="text-gray-300 normal-case font-normal text-[10px]">{{ t('c_legislature_pages.districts.district_count_paren', { count: props.stats.population_equality.district_count }) }}</span>
                                        <HelpBox mark-class="text-gray-300 text-[9px] ms-0.5" box-class="pointer-events-none absolute start-0 top-full mt-0.5 z-50 w-56 rounded bg-gray-700 border border-gray-600 p-1.5 text-[10px] text-gray-300 leading-snug shadow-lg">
                                            {{ t('c_legislature_pages.districts.equality_tip', 'Measures how evenly each district\'s population-per-seat matches the ideal "one person, one vote" standard. Lower deviation means each vote carries more equal weight.') }}
                                            <span class="block mt-1 text-gray-400">{{ t('c_legislature_pages.districts.equality_tip_sub', '(Includes all sub-national districts in this map.)') }}</span>
                                        </HelpBox>
                                    </div>
                                    <span class="text-gray-400 text-[10px] shrink-0">
                                        {{ t('c_legislature_pages.districts.avg', 'Avg') }} <span :class="qualityColor(props.stats.population_equality.avg_deviation_pct, 3, 7)">{{ percentText(props.stats.population_equality.avg_deviation_pct) }}</span>
                                    </span>
                                </div>

                                <!-- Tiers first -->
                                <div v-if="props.stats.population_equality.tiers" class="mb-1.5">
                                    <div class="space-y-0.5">
                                        <div class="flex items-baseline gap-1">
                                            <span class="text-emerald-400">&#9632;</span>
                                            <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.eq_good', 'Good (≤5%):') }}</span>
                                            <span class="text-gray-200">
                                                {{ props.stats.population_equality.tiers.good.count }}
                                                ({{ percentText(props.stats.population_equality.tiers.good.pct) }})
                                            </span>
                                            <span class="text-gray-300 ms-auto whitespace-nowrap">
                                                {{ formatPop(props.stats.population_equality.tiers.good.population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                                ({{ pct(props.stats.population_equality.tiers.good.population, props.stats.population_equality.total_population) }})
                                            </span>
                                        </div>
                                        <div class="flex items-baseline gap-1">
                                            <span class="text-amber-400">&#9632;</span>
                                            <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.eq_ok', 'OK (5-10%):') }}</span>
                                            <span class="text-gray-200">
                                                {{ props.stats.population_equality.tiers.ok.count }}
                                                ({{ percentText(props.stats.population_equality.tiers.ok.pct) }})
                                            </span>
                                            <span class="text-gray-300 ms-auto whitespace-nowrap">
                                                {{ formatPop(props.stats.population_equality.tiers.ok.population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                                ({{ pct(props.stats.population_equality.tiers.ok.population, props.stats.population_equality.total_population) }})
                                            </span>
                                        </div>
                                        <div class="flex items-baseline gap-1">
                                            <span class="text-red-400">&#9632;</span>
                                            <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.eq_bad', 'Bad (>10%):') }}</span>
                                            <span class="text-gray-200">
                                                {{ props.stats.population_equality.tiers.bad.count }}
                                                ({{ percentText(props.stats.population_equality.tiers.bad.pct) }})
                                            </span>
                                            <span class="text-gray-300 ms-auto whitespace-nowrap">
                                                {{ formatPop(props.stats.population_equality.tiers.bad.population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                                ({{ pct(props.stats.population_equality.tiers.bad.population, props.stats.population_equality.total_population) }})
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <!-- Extremes below distribution -->
                                <div v-if="props.stats.population_equality.most_over">
                                    <div class="flex items-baseline justify-between gap-2 mb-0.5">
                                        <span class="text-gray-300 text-[10px] uppercase font-semibold">{{ t('c_legislature_pages.districts.extremes', 'Extremes') }}</span>
                                        <span class="text-gray-400 text-[10px]">
                                            {{ t('c_legislature_pages.districts.range', 'Range') }}
                                            <span :class="qualityColor((props.stats.population_equality.range_ratio - 1) * 100, 5, 10)">
                                                {{ props.stats.population_equality.range_ratio }}:1
                                            </span>
                                        </span>
                                    </div>
                                    <div class="space-y-0.5">
                                        <div>
                                            <span class="text-emerald-400">&#9650;</span>
                                            <span class="text-gray-400">{{ t('c_legislature_pages.districts.over_rep', 'Over-rep:') }}</span>
                                            <a @click.prevent="focusDistrictFromStats(props.stats.population_equality.most_over.scope_id, props.stats.population_equality.most_over.district_id)"
                                               href="#" class="underline hover:text-cyan-300 cursor-pointer text-cyan-400">
                                                {{ props.stats.population_equality.most_over.district_label }}
                                            </a>
                                            <span class="text-emerald-400">
                                                (-{{ percentText(props.stats.population_equality.most_over.deviation_pct) }})
                                            </span>
                                        </div>
                                        <div>
                                            <span class="text-red-400">&#9660;</span>
                                            <span class="text-gray-400">{{ t('c_legislature_pages.districts.under_rep', 'Under-rep:') }}</span>
                                            <a @click.prevent="focusDistrictFromStats(props.stats.population_equality.most_under.scope_id, props.stats.population_equality.most_under.district_id)"
                                               href="#" class="underline hover:text-cyan-300 cursor-pointer text-cyan-400">
                                                {{ props.stats.population_equality.most_under.district_label }}
                                            </a>
                                            <span class="text-red-400">
                                                (+{{ percentText(props.stats.population_equality.most_under.deviation_pct) }})
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- ── 4. Shape Compactness ── -->
                            <div>
                                <div class="relative group flex items-baseline justify-between gap-2 mb-0.5">
                                    <div class="inline-flex items-center gap-1">
                                        <span class="text-gray-300 text-[10px] uppercase font-semibold">{{ t('c_legislature_pages.districts.shape_compactness', 'Shape Compactness') }}</span>
                                        <HelpBox mark-class="text-gray-300 text-[9px] ms-0.5" box-class="pointer-events-none absolute start-0 top-full mt-0.5 z-50 w-56 rounded bg-gray-700 border border-gray-600 p-1.5 text-[10px] text-gray-300 leading-snug shadow-lg">
                                            {{ t('c_legislature_pages.districts.compactness_tip', 'Measures whether the district\'s outer boundary is compact or irregular using the Convex Hull Ratio: district area divided by the area of its convex hull (1.0 = perfectly convex).') }}
                                        </HelpBox>
                                    </div>
                                    <span v-if="props.stats?.shape_compactness" class="text-gray-400 text-[10px] shrink-0">
                                        {{ t('c_legislature_pages.districts.mean', 'Mean') }} <span class="text-gray-300">{{ props.stats.shape_compactness.mean }}</span>
                                    </span>
                                </div>
                                <div v-if="props.stats?.shape_compactness" class="space-y-0.5">
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-emerald-400">&#9632;</span>
                                        <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.sc_compact', 'Compact (≥0.70):') }}</span>
                                        <span class="text-gray-200">{{ props.stats.shape_compactness.tiers.good.count }} ({{ percentText(props.stats.shape_compactness.tiers.good.pct) }})</span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.shape_compactness.tiers.good.population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                            ({{ pct(props.stats.shape_compactness.tiers.good.population, props.stats.shape_compactness.total_population) }})
                                        </span>
                                    </div>
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-amber-400">&#9632;</span>
                                        <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.sc_moderate', 'Moderate (0.50–0.70):') }}</span>
                                        <span class="text-gray-200">{{ props.stats.shape_compactness.tiers.ok.count }} ({{ percentText(props.stats.shape_compactness.tiers.ok.pct) }})</span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.shape_compactness.tiers.ok.population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                            ({{ pct(props.stats.shape_compactness.tiers.ok.population, props.stats.shape_compactness.total_population) }})
                                        </span>
                                    </div>
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-red-400">&#9632;</span>
                                        <span class="text-gray-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.sc_irregular', 'Irregular (<0.50):') }}</span>
                                        <span class="text-gray-200">{{ props.stats.shape_compactness.tiers.bad.count }} ({{ percentText(props.stats.shape_compactness.tiers.bad.pct) }})</span>
                                        <span class="text-gray-300 ms-auto whitespace-nowrap">
                                            {{ formatPop(props.stats.shape_compactness.tiers.bad.population) }} {{ t('c_legislature_pages.districts.pop_word', 'pop') }}
                                            ({{ pct(props.stats.shape_compactness.tiers.bad.population, props.stats.shape_compactness.total_population) }})
                                        </span>
                                    </div>
                                </div>
                                <span v-else class="text-gray-300 text-[10px]">{{ t('c_legislature_pages.districts.not_yet_computed', '— not yet computed') }}</span>
                            </div>

                            <!-- ── 5. Uniform Political Diversity ── -->
                            <div v-if="optimalLabel">
                                <div class="relative group inline-flex items-center gap-1 mb-1">
                                    <span class="text-gray-300 text-[10px] uppercase font-semibold">{{ t('c_legislature_pages.districts.uniform_political_diversity', 'Uniform Political Diversity') }}</span>
                                    <HelpBox mark-class="text-gray-300 text-[9px] ms-0.5" box-class="pointer-events-none absolute start-0 top-full mt-0.5 z-50 w-56 rounded bg-gray-700 border border-gray-600 p-1.5 text-[10px] text-gray-300 leading-snug shadow-lg">
                                        {{ t('c_legislature_pages.districts.diversity_tip', 'Tracks whether the current map produces evenly-sized districts. Optimal shows the mathematically ideal grouping for this scope. Suboptimal (if shown) is the best achievable given giants and floor exceptions. Current shows what has been committed so far.') }}
                                    </HelpBox>
                                </div>
                                <div class="space-y-0.5">
                                    <div class="flex items-baseline gap-1">
                                        <span class="text-gray-300 text-[10px] w-16 shrink-0">{{ t('c_legislature_pages.districts.optimal', 'Optimal:') }}</span>
                                        <span class="text-cyan-400 font-medium">{{ optimalLabel }}</span>
                                    </div>
                                    <div v-if="suboptimalLabel" class="flex items-baseline gap-1">
                                        <span class="text-gray-300 text-[10px] w-16 shrink-0">{{ t('c_legislature_pages.districts.suboptimal', 'Suboptimal:') }}</span>
                                        <span class="text-violet-400 font-medium">{{ suboptimalLabel }}</span>
                                    </div>
                                    <div v-if="currentConfigLabel" class="flex items-baseline gap-1">
                                        <span class="text-gray-300 text-[10px] w-16 shrink-0">{{ t('c_legislature_pages.districts.current', 'Current:') }}</span>
                                        <span class="text-amber-400">{{ currentConfigLabel }}</span>
                                    </div>
                                </div>
                            </div>

                        </div>
                        </div>
                    </template>
                    </Teleport>

                    <!-- Mass tools toolbar — ONE shape everywhere (2026-07-17 rework):
                         composite scopes get ⚡ Autoseed + ✕ Clear; a leaf giant gets the
                         SAME toolbar with the method selector added — the ⚡ button IS the
                         propose button, and picking '✏️ Manual draw' in the selector is
                         what reveals the draw tools below (no standalone Draw button). -->
                    <div class="flex items-center justify-center gap-1 px-3 py-2 border-b border-gray-800 bg-gray-900/50 shrink-0">
                        <select v-if="isLeafGiantScope"
                                v-model="leafTool"
                                :title="t('c_legislature_pages.districts.method_title', 'Districting method for this undivided area')"
                                class="flex-1 min-w-0 bg-gray-900 border border-gray-700 rounded px-1.5 py-1 text-xs text-gray-200 cursor-pointer">
                            <option v-for="tpl in AUTOSEED_TEMPLATES" :key="tpl.key" :value="tpl.key">
                                {{ tpl.label }}{{ tpl.hint ? ` — ${tpl.hint}` : '' }}
                            </option>
                            <option value="manual">{{ t('c_legislature_pages.districts.manual_draw', '✏️ Manual draw') }}</option>
                        </select>
                        <button v-if="isLeafGiantScope"
                                @click="previewAutoseedLines"
                                :disabled="leafTool === 'manual' || autoseedBusy || autoseedCommitBusy || !!autoseedPlan || !drawTargetIsDraft"
                                :title="leafTool === 'manual' ? t('c_legislature_pages.districts.autoseed_manual_title', 'Manual draw is selected — the draw tools below are active')
                                    : !drawTargetIsDraft ? t('c_legislature_pages.districts.autoseed_draft_title', 'Pick or create a draft plan first')
                                    : t('c_legislature_pages.districts.autoseed_propose_title', 'Propose a full plan with the selected method')"
                                class="px-2 py-1 rounded text-xs border transition-colors shrink-0"
                                :class="(leafTool === 'manual' || autoseedBusy || autoseedCommitBusy || !!autoseedPlan || !drawTargetIsDraft)
                                    ? 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'
                                    : 'bg-indigo-900 border-indigo-700 text-indigo-300 hover:bg-indigo-800 hover:text-white'">
                            {{ autoseedBusy ? t('c_legislature_pages.districts.proposing', '⚡ Proposing…') : t('c_legislature_pages.districts.autoseed', '⚡ Autoseed') }}
                        </button>
                        <button v-else
                                @click="openMassTool('reseed')"
                                :disabled="massToolRunning || massJobRunning"
                                class="px-2 py-1 rounded text-xs border transition-colors"
                                :class="massToolRunning || massJobRunning
                                    ? 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'
                                    : massToolPanel === 'reseed'
                                        ? 'bg-indigo-700 border-indigo-500 text-white'
                                        : 'bg-indigo-900 border-indigo-700 text-indigo-300 hover:bg-indigo-800 hover:text-white'">
                            {{ t('c_legislature_pages.districts.autoseed', '⚡ Autoseed') }}
                        </button>
                        <button @click="openMassTool('clear')"
                                :disabled="massToolRunning || massJobRunning"
                                class="px-2 py-1 rounded text-xs border transition-colors shrink-0"
                                :class="massToolRunning || massJobRunning
                                    ? 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'
                                    : massToolPanel === 'clear'
                                        ? 'bg-red-700 border-red-500 text-white'
                                        : 'bg-red-900 border-red-800 text-red-300 hover:bg-red-800 hover:text-white'">
                            {{ t('c_legislature_pages.districts.clear', '✕ Clear') }}
                        </button>
                    </div>

                    <!-- ── Wizard Stepper control rows (always visible) ───────────────
                         Row 1: ← prev  |  ↑ parent name (center)  |  next →
                         Row 2: Auto-seed □  Skip □  Auto Step □  [delay]  · N/M [·Xs] -->

                        <!-- Row 1: three-column navigation grid -->
                        <div class="shrink-0 grid grid-cols-3 gap-1 px-2 py-1.5 bg-violet-950 border-b border-violet-800">
                            <!-- Left: previous scope (wraps from first → last) -->
                            <button @click="wizardStepBackward"
                                    :disabled="wizardSteps.length === 0 || wizardLoading"
                                    :title="wizardSteps.length > 0 ? (wizardStepLabel(wizardSteps[(wizardCurrentIndex - 1 + wizardSteps.length) % wizardSteps.length]) ?? '') : ''"
                                    class="flex items-center gap-1 px-2 py-0.5 rounded text-xs border border-violet-700
                                           text-violet-300 hover:bg-violet-800 transition-colors
                                           disabled:opacity-40 disabled:cursor-not-allowed min-w-0">
                                ←&nbsp;<span class="truncate">{{ wizardSteps.length > 0 ? (wizardStepLabel(wizardSteps[(wizardCurrentIndex - 1 + wizardSteps.length) % wizardSteps.length]) ?? '—') : '—' }}</span>
                            </button>
                            <!-- Centre: parent scope (↑ up) -->
                            <button @click="wizardStepUp"
                                    :disabled="props.ancestors.length < 2 || wizardLoading"
                                    :title="props.ancestors[props.ancestors.length - 2]?.name"
                                    class="flex items-center justify-center gap-1 px-2 py-0.5 rounded text-xs border border-violet-700
                                           text-violet-300 hover:bg-violet-800 transition-colors
                                           disabled:opacity-40 disabled:cursor-not-allowed min-w-0">
                                <span class="shrink-0">↑</span>
                                <span class="truncate">{{ props.ancestors[props.ancestors.length - 2]?.name ?? '—' }}</span>
                            </button>
                            <!-- Right: next scope (wraps from last → first) -->
                            <button @click="wizardStepForward"
                                    :disabled="wizardSteps.length === 0 || wizardLoading"
                                    :title="wizardSteps.length > 0 ? (wizardStepLabel(wizardSteps[(wizardCurrentIndex + 1) % wizardSteps.length]) ?? '') : ''"
                                    class="flex items-center justify-end gap-1 px-2 py-0.5 rounded text-xs border border-violet-700
                                           text-violet-300 hover:bg-violet-800 transition-colors
                                           disabled:opacity-40 disabled:cursor-not-allowed min-w-0">
                                <span class="truncate">{{ wizardSteps.length > 0 ? (wizardStepLabel(wizardSteps[(wizardCurrentIndex + 1) % wizardSteps.length]) ?? '—') : '—' }}</span>&nbsp;→
                            </button>
                        </div>
                        <!-- Row 2: options / in-progress indicator + pagination -->
                        <div class="shrink-0 flex flex-wrap items-center gap-x-2.5 gap-y-1 px-3 py-1.5 bg-violet-900/20 border-b border-violet-800">
                            <template v-if="massToolRunning">
                                <span class="w-2.5 h-2.5 rounded-full bg-violet-400 animate-ping shrink-0"></span>
                                <span v-if="massProgress" class="text-[10px] text-violet-300 font-medium truncate">
                                    {{ massProgress.current_scope }}
                                    <span class="text-violet-500 ms-0.5">{{ massProgress.completed + 1 }}/{{ massProgress.total }}</span>
                                </span>
                                <span v-else class="text-[10px] text-violet-300 animate-pulse font-medium">{{ t('c_legislature_pages.districts.seeding', 'Seeding…') }}</span>
                            </template>
                            <template v-else>
                                <label class="flex items-center gap-1 cursor-pointer shrink-0">
                                    <input type="checkbox" v-model="wizardAutoSeed" class="w-3 h-3 accent-violet-400">
                                    <span class="text-[10px] text-violet-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.wizard_auto_seed', 'Auto-seed') }}</span>
                                </label>
                                <label class="flex items-center gap-1 cursor-pointer shrink-0">
                                    <input type="checkbox" v-model="wizardSkipSeeded" class="w-3 h-3 accent-violet-400">
                                    <span class="text-[10px] text-violet-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.wizard_skip', 'Skip Complete') }}</span>
                                </label>
                                <label class="flex items-center gap-1 cursor-pointer shrink-0">
                                    <input type="checkbox" v-model="wizardAutoStep" class="w-3 h-3 accent-violet-400">
                                    <span class="text-[10px] text-violet-400 whitespace-nowrap">{{ t('c_legislature_pages.districts.wizard_auto_step', 'Auto Step') }}</span>
                                </label>
                                <select v-if="wizardAutoStep"
                                        v-model.number="wizardAutoDelay"
                                        :title="t('c_legislature_pages.districts.auto_step_delay', 'Auto-step delay')"
                                        class="shrink-0 text-[10px] bg-violet-900 border border-violet-700 rounded
                                               text-violet-200 py-0 px-1 leading-tight cursor-pointer">
                                    <option :value="3">3s</option>
                                    <option :value="5">5s</option>
                                    <option :value="10">10s</option>
                                    <option :value="15">15s</option>
                                    <option :value="30">30s</option>
                                    <option :value="60">60s</option>
                                    <option :value="120">2m</option>
                                </select>
                            </template>
                            <!-- Pagination + live countdown — pushed to far right -->
                            <span v-if="wizardCurrentIndex >= 0 && wizardSteps.length > 0"
                                  class="ms-auto text-[10px] tabular-nums shrink-0"
                                  :class="wizardLoading ? 'text-violet-600 animate-pulse' : 'text-violet-500'">
                                {{ wizardCurrentIndex + 1 }}/{{ wizardSteps.length }}
                                <span v-if="wizardAutoCountdown > 0"
                                      class="ms-0.5 font-bold text-violet-300">· {{ wizardAutoCountdown }}s</span>
                            </span>
                        </div>

                    <!-- Scope picker panel -->
                    <div v-if="massToolPanel !== null"
                         class="shrink-0 border-b border-gray-700 bg-gray-900/80 px-3 py-3">
                        <div class="flex items-center justify-between mb-2">
                            <span class="text-xs font-semibold text-white">
                                {{ massToolPanel === 'reseed' ? t('c_legislature_pages.districts.reseed', '⚡ Reseed') : t('c_legislature_pages.districts.clear', '✕ Clear') }}{{ tail(t('c_legislature_pages.districts.choose_scope', '— choose scope')) }}
                            </span>
                            <button @click="closeMassToolPanel" class="text-xs text-gray-300 hover:text-gray-300">✕</button>
                        </div>
                        <div class="flex flex-col gap-1">
                            <button v-for="opt in visibleMassScopes" :key="opt.key"
                                    @click="massToolScope = opt.key"
                                    class="text-start px-2 py-1.5 rounded text-xs border transition-colors w-full"
                                    :class="massToolScope === opt.key
                                        ? 'bg-gray-700 border-gray-500 text-white'
                                        : 'bg-gray-900 border-gray-700 text-gray-400 hover:text-gray-200 hover:border-gray-600'">
                                <div class="font-medium">{{ opt.label }}</div>
                                <div class="text-gray-300 text-[10px] mt-0.5">{{ opt.desc }}</div>
                                <div v-if="opt.warn" class="text-amber-400 text-[10px] mt-0.5">{{ t('c_legislature_pages.districts.slow_warn', '⚠ May be slow for large legislatures') }}</div>
                            </button>
                        </div>
                        <div class="flex items-center justify-end gap-2 mt-3">
                            <button @click="closeMassToolPanel"
                                    class="px-3 py-1 rounded text-xs border bg-gray-800 border-gray-700 text-gray-400 hover:text-white transition-colors">
                                {{ t('c_legislature_pages.districts.cancel', 'Cancel') }}
                            </button>
                            <button @click="runMassTool"
                                    :disabled="!massToolScope || massToolRunning"
                                    class="px-3 py-1 rounded text-xs border transition-colors"
                                    :class="!massToolScope || massToolRunning
                                        ? 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'
                                        : massToolPanel === 'clear'
                                            ? 'bg-red-700 border-red-600 text-white hover:bg-red-600'
                                            : 'bg-indigo-700 border-indigo-600 text-white hover:bg-indigo-600'">
                                {{ t('c_legislature_pages.districts.run', 'Run') }}
                            </button>
                        </div>
                    </div>

                    <!-- Scrollable content area -->
                    <div ref="sidebarListEl" class="lm-sidebar-list flex-1 min-h-48 scroll-pt-10 overflow-y-auto overflow-x-hidden">

                    <!-- Rounding readiness banner -->
                    <div v-if="roundingReady"
                         class="px-3 py-2 bg-emerald-950 border-b border-emerald-800 text-xs text-emerald-300 flex items-center gap-2 shrink-0">
                        <span class="text-emerald-500">✓</span>
                        <span>{{ t('c_legislature_pages.districts.rounding_ready', 'All compositable jurisdictions assigned — expand subdivisions in the sidebar to continue.') }}</span>
                    </div>

                    <!-- Phase H — manual draw panel: a childless leaf giant is subdivided by hand. -->
                    <div v-if="isLeafGiantScope"
                         class="px-3 py-2 border-b border-amber-800 bg-amber-950/40 text-xs shrink-0">
                        <!-- Shared authorship note — one line for every disabled control below. -->
                        <div v-if="!canDraw" class="text-amber-400/90 mb-1.5">
                            {{ t('c_legislature_pages.districts.draw_locked', '🔒 Drawing files F-ELB-008 — requires a seated election-board member (R-08).') }}
                        </div>
                        <!-- DEV — not part of the application: flips can_draw by seating
                             the signed-in user on the board via the dev-only route. -->
                        <div v-if="devSeatVisible"
                             class="flex items-center gap-1.5 flex-wrap mb-1.5 px-1.5 py-1 rounded border border-fuchsia-800/60 bg-fuchsia-950/30 text-[10px] text-fuchsia-300">
                            <span class="font-semibold shrink-0">{{ t('c_legislature_pages.districts.dev_label', 'DEV — not part of the application:') }}</span>
                            <button class="underline hover:text-white disabled:opacity-60"
                                    :disabled="devSeatBusy"
                                    @click="devSeatMe">{{ devSeatBusy ? t('c_legislature_pages.districts.dev_seating', 'Seating…') : t('c_legislature_pages.districts.dev_seat_me', 'Seat me on this board') }}</button>
                            <span v-if="devSeatMsg" class="text-red-400">{{ devSeatMsg }}</span>
                        </div>
                        <!-- 2026-07-17 rework: the method selector + ⚡ Autoseed live in the
                             toolbar above (one shape with composite scopes); this panel holds
                             the hint, the warnings, and — only when '✏️ Manual draw' is the
                             selected method — the draw tools. -->
                        <template v-if="!drawMode && !autoseedPlan">
                            <div class="text-amber-300">
                                {{ t('c_legislature_pages.districts.undivided_before', 'Undivided area — no child units. Its') }} <span class="font-semibold">{{ scope_seats }}</span>{{ tail(t('c_legislature_pages.districts.undivided_after', 'seats are cut from its territory: pick a method above and ⚡ Autoseed, or choose ✏️ Manual draw.')) }}
                            </div>
                            <!-- Drawing NEVER mints a plan from this panel — draft creation lives
                                 only at the map controls (operator ruling: no silent drafts). -->
                            <div v-if="!drawTargetIsDraft" class="text-amber-400/90 mt-1">
                                {{ t('c_legislature_pages.districts.edits_draft_plan', 'Districting edits a draft plan — pick or create one with the [+] beside the MAP selector above.') }}
                            </div>
                            <div v-if="autoseedError" class="text-red-400 mt-1">{{ autoseedError }}</div>
                        </template>

                        <!-- Autoseed-lines proposal — replaces the hint row until accepted or discarded. -->
                        <template v-else-if="!drawMode">
                            <div class="flex items-center justify-between gap-2 mb-1">
                                <span class="text-amber-300 font-semibold">{{ t('c_legislature_pages.districts.autoseed_proposal', '⚡ Autoseed proposal') }}</span>
                                <!-- Labels the PLAN's template (what commit will send), not the picker's. -->
                                <span class="text-gray-300 tabular-nums shrink-0">
                                    {{ autoseedTemplateLabel(autoseedPlan.template) }}<template v-if="autoseedPlan.cuts.length"> · {{ t('c_legislature_pages.districts.cuts_n', { n: autoseedPlan.cuts.length }, autoseedPlan.cuts.length) }}</template>
                                </span>
                            </div>
                            <div class="text-amber-300/80 mb-1">
                                {{ t('c_legislature_pages.districts.plan_summary', { d: autoseedPlan.districts.length, count: autoseedPlan.districts.length, s: autoseedSeatTotal, q: formatPop(autoseedPlan.quota), p: formatPop(autoseedPlan.total_pop) }) }}
                            </div>
                            <div class="flex items-center gap-1.5 px-1.5 text-[10px] text-gray-300">
                                <span class="w-2 shrink-0"></span>
                                <span class="flex-1">{{ t('c_legislature_pages.districts.col_district', 'District') }}</span>
                                <span class="w-8 text-end shrink-0">{{ t('c_legislature_pages.districts.col_seats', 'Seats') }}</span>
                                <span class="w-12 text-end shrink-0">{{ t('c_legislature_pages.districts.col_pop', 'Pop') }}</span>
                                <span class="w-10 text-end shrink-0" :title="t('c_legislature_pages.districts.dev_title', 'Per-seat population deviation')">{{ t('c_legislature_pages.districts.col_dev', 'Dev') }}</span>
                                <span class="w-8 text-end shrink-0" :title="t('c_legislature_pages.districts.chr_title', 'Convex-hull ratio (compactness)')">{{ t('c_legislature_pages.districts.col_chr', 'CHR') }}</span>
                            </div>
                            <div class="space-y-0.5">
                                <div v-for="(d, i) in autoseedPlan.districts" :key="d.path"
                                     class="flex items-center gap-1.5 px-1.5 py-0.5 rounded bg-gray-900/60">
                                    <span class="shrink-0 w-2 h-2 rounded-full" :style="{ background: districtFillColor(i) }"></span>
                                    <span class="font-mono text-gray-300 flex-1 min-w-0 break-words" :title="d.path">{{ d.path }}</span>
                                    <span class="tabular-nums text-gray-200 w-8 text-end shrink-0">{{ d.seats }}</span>
                                    <span class="tabular-nums text-gray-400 w-12 text-end shrink-0">{{ formatPop(d.pop) }}</span>
                                    <span class="tabular-nums w-10 text-end shrink-0"
                                          :class="qualityColor(Math.abs(d.per_seat_deviation_pct), 5, 10)">{{ percentText(d.per_seat_deviation_pct, 1) }}</span>
                                    <span class="tabular-nums text-gray-300 w-8 text-end shrink-0">{{ fixedText(d.convex_hull_ratio, 2) }}</span>
                                </div>
                            </div>
                            <!-- Committing over live drawn districts 422s without explicit
                                 replace — surface the retirement up front instead. -->
                            <div v-if="(autoseedPlan.existing_districts ?? 0) > 0" class="text-amber-400/90 mt-1">
                                {{ t('c_legislature_pages.districts.accept_retires_n', { n: autoseedPlan.existing_districts }, autoseedPlan.existing_districts) }}
                            </div>
                            <div class="flex items-center gap-2 mt-1.5">
                                <button class="flex-1 px-2 py-1 rounded text-white"
                                        :class="(autoseedCommitBusy || !canDraw || !drawTargetIsDraft) ? 'bg-gray-700 cursor-not-allowed opacity-70' : 'bg-emerald-600 hover:bg-emerald-500'"
                                        :disabled="autoseedCommitBusy || !canDraw || !drawTargetIsDraft"
                                        @click="acceptAutoseedPlan({ replace: (autoseedPlan.existing_districts ?? 0) > 0 })">{{
                                            autoseedCommitBusy ? t('c_legislature_pages.districts.committing', 'Committing…')
                                            : (autoseedPlan.existing_districts ?? 0) > 0 ? t('c_legislature_pages.districts.accept_replace', { n: autoseedPlan.existing_districts })
                                            : t('c_legislature_pages.districts.accept_plan', 'Accept plan') }}</button>
                                <button class="px-2 py-1 rounded bg-gray-700 hover:bg-gray-600 text-gray-200 disabled:opacity-60"
                                        :disabled="autoseedCommitBusy"
                                        @click="discardAutoseedPlan">{{ t('c_legislature_pages.districts.discard', 'Discard') }}</button>
                            </div>
                            <!-- Accept commits into the SELECTED plan — never a freshly minted one
                                 (operator ruling: draft creation lives at the map controls only). -->
                            <div v-if="!drawTargetIsDraft" class="text-amber-400/90 mt-1">
                                {{ t('c_legislature_pages.districts.drawing_edits_draft', 'Drawing edits a draft plan — pick or create one with the [+] beside the MAP selector above.') }}
                            </div>
                            <div v-if="autoseedError || drawError" class="text-red-400 mt-1">{{ autoseedError || drawError }}</div>
                        </template>
                        <!-- Narrow portrait: the fixed bottom bar (teleported to body) carries the
                             controls; the panel keeps only the exit so nothing is duplicated. -->
                        <template v-else-if="showMobileDrawBar">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-amber-300/80">{{ t('c_legislature_pages.districts.draw_controls_bottom', 'Draw controls are in the bar at the bottom of the screen.') }}</span>
                                <button class="px-2 py-0.5 rounded bg-gray-700 hover:bg-gray-600 text-gray-200 shrink-0" @click="exitDrawMode">{{ t('c_legislature_pages.districts.done', 'Done') }}</button>
                            </div>
                        </template>
                        <template v-else>
                            <div class="flex items-center justify-between gap-2 mb-1.5">
                                <div class="inline-flex rounded overflow-hidden border border-amber-800 text-[11px]">
                                    <button class="px-2 py-0.5"
                                            :class="drawMethod === 'split' ? 'bg-amber-600 text-white' : 'text-amber-300 hover:bg-amber-900/40'"
                                            @click="setDrawMethod('split')">{{ t('c_legislature_pages.districts.split_line', '📏 Split line') }}</button>
                                    <button class="px-2 py-0.5"
                                            :class="drawMethod === 'polygon' ? 'bg-amber-600 text-white' : 'text-amber-300 hover:bg-amber-900/40'"
                                            @click="setDrawMethod('polygon')">{{ t('c_legislature_pages.districts.polygon', '✏️ Polygon') }}</button>
                                </div>
                                <button class="px-2 py-0.5 rounded bg-gray-700 hover:bg-gray-600 text-gray-200 shrink-0" @click="exitDrawMode">{{ t('c_legislature_pages.districts.done', 'Done') }}</button>
                            </div>

                            <!-- Split-line: tap two points, see population each side. -->
                            <template v-if="drawMethod === 'split'">
                                <div class="text-amber-300/80 mb-1">{{ t('c_legislature_pages.districts.split_hint', 'Tap the start of the cut, then tap the end — drag the dots to adjust; both sides update live.') }}</div>
                                <div v-if="splitSides" class="space-y-1">
                                    <div v-for="(s, i) in splitSides.sides" :key="i"
                                         class="flex items-center justify-between gap-2 px-1.5 py-0.5 rounded"
                                         :class="s.in_band ? 'bg-emerald-950/40' : 'bg-red-950/40'">
                                        <span class="text-gray-400">{{ t('c_legislature_pages.districts.side', { side: i === 0 ? 'A' : 'B' }) }}</span>
                                        <span class="tabular-nums text-gray-200">{{ formatPop(s.population) }}</span>
                                        <span class="tabular-nums shrink-0" :class="s.in_band ? 'text-emerald-400' : 'text-red-400'">
                                            {{ t('c_legislature_pages.districts.seats_n', { n: s.implied_seats }, s.implied_seats) }}
                                            <span class="text-gray-300">({{ s.implied_fractional_seats }})</span>
                                        </span>
                                    </div>
                                    <button class="w-full mt-1 px-2 py-1 rounded border border-amber-700 bg-amber-900/40 text-amber-200 hover:bg-amber-800/40 disabled:opacity-60 disabled:cursor-not-allowed"
                                            :disabled="snapBusy || drawBusy"
                                            @click="snapToBalance">{{ snapBusy ? t('c_legislature_pages.districts.balancing', 'Balancing…') : t('c_legislature_pages.districts.snap_balance', '⚖ Snap to balance') }}</button>
                                    <button class="w-full mt-1 px-2 py-1 rounded text-white"
                                            :class="(splitCommitReady && !drawBusy && !snapBusy && canDraw) ? 'bg-emerald-600 hover:bg-emerald-500' : 'bg-gray-700 cursor-not-allowed opacity-70'"
                                            :disabled="!splitCommitReady || drawBusy || snapBusy || !canDraw"
                                            @click="commitSplit">{{ drawBusy ? t('c_legislature_pages.districts.saving', 'Saving…') : (splitCommitReady ? t('c_legislature_pages.districts.commit_both', 'Commit both districts') : t('c_legislature_pages.districts.out_of_band', 'A side is out of band — move the line')) }}</button>
                                </div>
                                <div v-else-if="drawBusy" class="text-gray-300">{{ t('c_legislature_pages.districts.measuring', 'Measuring…') }}</div>
                            </template>

                            <!-- Freeform polygon (secondary). -->
                            <template v-else>
                                <div class="text-amber-300/80 mb-1">{{ t('c_legislature_pages.districts.polygon_hint', 'Draw a polygon with the ▢ tool (top-left, under zoom). Vertices snap to the giant\'s outline and drawn-district borders — hold Alt to disable.') }}</div>
                                <!-- Everything not yet drawn, staged as one reviewable piece. -->
                                <button v-if="districtsRef.length > 0"
                                        class="w-full mb-1.5 px-2 py-1 rounded border border-amber-700 bg-amber-900/40 text-amber-200 hover:bg-amber-800/40 disabled:opacity-60 disabled:cursor-not-allowed"
                                        :disabled="remainderBusy || drawBusy"
                                        @click="fillRemainder">{{ remainderBusy ? t('c_legislature_pages.districts.filling', 'Filling…') : t('c_legislature_pages.districts.fill_remainder', '▣ Fill remainder') }}</button>
                                <div v-if="drawProbe" class="space-y-1">
                                    <div class="flex items-center justify-between">
                                        <span class="text-gray-400">{{ t('c_legislature_pages.districts.population', 'Population') }}</span>
                                        <span class="tabular-nums text-gray-200">{{ formatPop(drawProbe.population) }}</span>
                                    </div>
                                    <div class="flex items-center justify-between">
                                        <span class="text-gray-400">{{ t('c_legislature_pages.districts.implied_seats', 'Implied seats') }}</span>
                                        <span class="tabular-nums" :class="drawProbe.in_band ? 'text-emerald-400' : 'text-red-400'">
                                            {{ drawProbe.implied_seats }}
                                            <span class="text-gray-300">({{ drawProbe.implied_fractional_seats }})</span>
                                        </span>
                                    </div>
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span :class="drawProbe.in_band ? 'text-emerald-400' : 'text-red-400'">{{ drawProbe.in_band ? t('c_legislature_pages.districts.in_band', '✓ in band') : t('c_legislature_pages.districts.out_band', '✕ out of band') }}</span>
                                        <span :class="drawProbe.contiguous ? 'text-emerald-400' : 'text-red-400'">{{ drawProbe.contiguous ? t('c_legislature_pages.districts.probe_contiguous', '✓ contiguous') : t('c_legislature_pages.districts.probe_split', '✕ split') }}</span>
                                        <span :class="drawProbe.within_giant ? 'text-emerald-400' : 'text-red-400'">{{ drawProbe.within_giant ? t('c_legislature_pages.districts.probe_inside', '✓ inside') : t('c_legislature_pages.districts.probe_outside', '✕ outside') }}</span>
                                    </div>
                                    <div v-if="drawProbe.clipped" class="text-amber-400/80">{{ t('c_legislature_pages.districts.trimmed_to', { name: scope.name }) }}</div>
                                    <button class="w-full mt-1 px-2 py-1 rounded text-white"
                                            :class="(drawCommitReady && !drawBusy && canDraw) ? 'bg-emerald-600 hover:bg-emerald-500' : 'bg-gray-700 cursor-not-allowed opacity-70'"
                                            :disabled="!drawCommitReady || drawBusy || !canDraw"
                                            @click="commitDraw">{{ drawBusy ? t('c_legislature_pages.districts.saving', 'Saving…') : t('c_legislature_pages.districts.commit_district', 'Commit district') }}</button>
                                </div>
                                <div v-else-if="drawBusy" class="text-gray-300">{{ t('c_legislature_pages.districts.measuring', 'Measuring…') }}</div>
                            </template>

                            <div v-if="drawError" class="text-red-400 mt-1">{{ drawError }}</div>
                        </template>

                        <!-- Undo the most recent commit (split / polygon / autoseed accept). -->
                        <button v-if="undoStack.length && !showMobileDrawBar"
                                class="w-full mt-1.5 px-2 py-1 rounded border border-gray-700 bg-gray-800/60 text-gray-300 hover:text-red-300 hover:border-red-800 disabled:opacity-60 disabled:cursor-not-allowed"
                                :disabled="undoBusy || !canDraw"
                                @click="undoLastCommit">{{ undoBusy ? t('c_legislature_pages.districts.undoing', 'Undoing…') : t('c_legislature_pages.districts.undo_last', { label: undoStack[undoStack.length - 1].label }) }}</button>
                    </div>

                    <!-- Phase 5e — drawn-district list: at a leaf-giant scope the districts
                         prop carries the DRAWN districts (there is no children table to
                         show), so the sidebar lists them with the map layer's colors. -->
                    <template v-if="showLeafDrawnList">
                        <div class="flex items-center gap-1.5 px-3 py-1 bg-gray-900/80 border-b border-gray-700 text-xs text-gray-300 shrink-0 sticky top-0 z-10">
                            <span class="w-2.5 shrink-0"></span><!-- dot spacer -->
                            <span class="flex-1">{{ t('c_legislature_pages.districts.drawn_district', 'Drawn district') }}</span>
                            <span class="w-8 text-end shrink-0">{{ t('c_legislature_pages.districts.col_seats', 'Seats') }}</span>
                            <span class="w-16 text-end shrink-0">{{ t('c_legislature_pages.districts.population', 'Population') }}</span>
                            <span class="w-4 shrink-0"></span><!-- delete spacer -->
                        </div>
                        <div v-for="d in leafDrawnDistricts" :key="d.id" class="border-b border-gray-800">
                            <div class="flex items-center gap-1.5 px-3 py-1.5 text-xs">
                                <span class="shrink-0 w-2.5 h-2.5 rounded-full" :style="{ background: districtFillColor(d.colorIndex) }"></span>
                                <span class="font-mono text-gray-100 flex-1 min-w-0 break-words" :title="d.label">{{ d.label }}</span>
                                <span class="tabular-nums font-semibold w-8 text-end shrink-0" :class="seatClass(d.seats)">{{ d.seats }}</span>
                                <span class="tabular-nums text-gray-400 w-16 text-end shrink-0">{{ d.population > 0 ? formatPop(d.population) : '—' }}</span>
                                <button class="shrink-0 w-4 text-center text-gray-300 hover:text-red-400 transition-colors disabled:opacity-50 disabled:cursor-wait"
                                        :disabled="deletingDrawnId !== null"
                                        :title="t('c_legislature_pages.districts.delete_named', { label: d.label })"
                                        @click="deleteDrawnDistrict(d)">{{ deletingDrawnId === d.id ? '…' : '🗑' }}</button>
                            </div>
                            <!-- Quality strip — mirrors the composite district rows' bands -->
                            <div class="flex items-center gap-2 px-3 py-0.5 border-t border-gray-800/40 bg-gray-900/40 text-[10px] tabular-nums flex-wrap">
                                <span :style="{ color: devColor(d.deviation) }"
                                      :title="t('c_legislature_pages.districts.dev_deviation_title', 'Population deviation from ideal quota per seat')">{{ devLabel(d.deviation) }}</span>
                                <span class="text-gray-700">·</span>
                                <span :style="{ color: chrColor(d.chr) }" :title="shapeLabel(d.chr)">{{ t('c_legislature_pages.districts.col_chr', 'CHR') }} {{ chrLabel(d.chr) }}</span>
                                <span class="text-gray-700">·</span>
                                <span :style="{ color: contigColor(d.contiguous) }">{{ contigLabel(d.contiguous) }}</span>
                                <span class="text-gray-700">·</span>
                                <span :style="{ color: integrityColor(d.intact) }">{{ integrityLabel(d.intact) }}</span>
                            </div>
                        </div>
                    </template>

                    <template v-else>
                    <!-- Sort header -->
                    <div class="flex items-center gap-1 px-3 py-1 bg-gray-900/80 border-b border-gray-700 text-xs text-gray-300 shrink-0 sticky top-0 z-10">
                        <span class="w-3 shrink-0"></span><!-- dot spacer -->
                        <button class="flex-1 text-start hover:text-gray-300 truncate" @click="toggleSort('name')">{{ t('c_legislature_pages.districts.sort_name', 'Name') }}{{ sortIndicator('name') }}</button>
                        <button class="w-12 text-end hover:text-gray-300 shrink-0" @click="toggleSort('seats')">{{ t('c_legislature_pages.districts.col_seats', 'Seats') }}{{ sortIndicator('seats') }}</button>
                        <button class="w-20 text-end hover:text-gray-300 shrink-0" @click="toggleSort('pop')">{{ t('c_legislature_pages.districts.population', 'Population') }}{{ sortIndicator('pop') }}</button>
                        <button class="w-12 text-end hover:text-gray-300 shrink-0" @click="toggleSort('frac')">{{ t('c_legislature_pages.districts.sort_rep', 'Rep') }}{{ sortIndicator('frac') }}</button>
                        <span class="w-4 shrink-0"></span><!-- chevron spacer -->
                    </div>

                    <!-- Unified district + expandable node list -->
                    <template v-for="(row, ri) in sidebarRows" :key="ri">

                        <!-- Top-level district row (with full expansion) -->
                        <div v-if="row.type === 'district' && !row.nested"
                             :data-district-id="row.district.id"
                             class="border-b border-gray-800">

                            <!-- District header row -->
                            <div class="flex items-center gap-1 px-3 py-2 cursor-pointer select-none"
                                 :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }"
                                 :class="selectedDistrictId === row.district.id ? 'bg-gray-800' : 'hover:bg-gray-800/50'"
                                 @click="toggleSelectDistrict(row.district.id)"
                                 @mouseenter="highlightJids(row.district.members.map(m => m.id))"
                                 @mouseleave="unhighlightJids(row.district.members.map(m => m.id))">
                                <span class="shrink-0 w-2.5 h-2.5 rounded-full me-0.5" :style="{ background: districtFillColor(row.district.color_index) }"></span>
                                <span class="font-mono text-xs text-gray-100 flex-1 min-w-0 break-words">{{ row.district.name ?? '' }}</span>
                                <span class="text-xs font-semibold w-12 text-end shrink-0"
                                      :class="row.district.fractional_seats < FLOOR_OVERRIDE ? 'text-amber-400' : seatClass(row.district.seats)"
                                      :title="row.district.fractional_seats < FLOOR_OVERRIDE ? t('c_legislature_pages.districts.floor_override_title', 'Floor override — fractional seats rounds below minimum without override') : undefined">{{ row.district.seats }}</span>
                                <span class="text-xs text-gray-400 tabular-nums w-20 text-end shrink-0">
                                    {{ (() => {
                                        const dp = row.district.population
                                        if (dp > 0) return formatPop(dp)
                                        const ms = row.district.members.reduce((s, m) => s + m.population, 0)
                                        return ms > 0 ? formatPop(ms) : '—'
                                    })() }}
                                </span>
                                <span class="text-xs text-gray-300 tabular-nums w-12 text-end shrink-0">
                                    {{ fixedText(row.district.fractional_seats > 0
                                        ? row.district.fractional_seats
                                        : row.district.members.reduce((s, m) => s + m.fractional_seats, 0)
                                    , 2) }}
                                </span>
                                <span class="text-gray-300 text-xs transition-transform shrink-0"
                                      :class="selectedDistrictId === row.district.id ? 'rotate-90' : ''">›</span>
                            </div>

                            <!-- Quality strip — always visible, mirrors Map Quality section labels -->
                            <div class="flex items-center gap-2 px-3 py-0.5 border-b border-gray-800/60 bg-gray-900/40 text-[10px] tabular-nums flex-wrap"
                                 :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }">
                                <!-- Population deviation -->
                                <span :style="{ color: devColor((() => {
                                    const frac = row.district.fractional_seats > 0
                                        ? row.district.fractional_seats
                                        : row.district.members.reduce((s,m) => s + m.fractional_seats, 0)
                                    return row.district.seats > 0 ? (frac / row.district.seats - 1) * 100 : null
                                })()) }"
                                      :title="t('c_legislature_pages.districts.dev_deviation_title', 'Population deviation from ideal quota per seat')">
                                    {{ devLabel((() => {
                                        const frac = row.district.fractional_seats > 0
                                            ? row.district.fractional_seats
                                            : row.district.members.reduce((s,m) => s + m.fractional_seats, 0)
                                        return row.district.seats > 0 ? (frac / row.district.seats - 1) * 100 : null
                                    })()) }}
                                </span>
                                <span class="text-gray-700">·</span>
                                <!-- Compactness (CHR) -->
                                <span :style="{ color: chrColor(row.district.convex_hull_ratio) }"
                                      :title="shapeLabel(row.district.convex_hull_ratio)">
                                    {{ t('c_legislature_pages.districts.col_chr', 'CHR') }} {{ chrLabel(row.district.convex_hull_ratio) }}
                                </span>
                                <span class="text-gray-700">·</span>
                                <!-- Contiguity -->
                                <span :style="{ color: contigColor(row.district.is_contiguous) }"
                                      :title="row.district.is_contiguous === true ? t('c_legislature_pages.districts.contig_yes_title', 'Contiguous') : row.district.is_contiguous === false ? t('c_legislature_pages.districts.contig_no_title', 'Non-contiguous') : t('c_legislature_pages.districts.contig_unknown_title', 'Contiguity not yet computed')">
                                    {{ contigLabel(row.district.is_contiguous) }}
                                </span>
                                <span class="text-gray-700">·</span>
                                <!-- Community Integrity -->
                                <span :style="{ color: integrityColor(row.district.has_integrity) }"
                                      :title="row.district.has_integrity === true ? t('c_legislature_pages.districts.integrity_yes_title', 'Drawn along admin boundaries') : row.district.has_integrity === false ? t('c_legislature_pages.districts.integrity_no_title', 'Leaf giant — requires manual line-drawing') : t('c_legislature_pages.districts.integrity_unknown_title', 'Integrity not computed')">
                                    {{ integrityLabel(row.district.has_integrity) }}
                                </span>
                            </div>

                            <!-- Expanded member list -->
                            <div v-if="selectedDistrictId === row.district.id" class="bg-gray-850">

                                <!-- Action bar (at top so controls are immediately visible) -->
                                <div class="px-3 py-2 flex items-center gap-2 flex-wrap border-b border-gray-700 bg-gray-900/50">
                                    <template v-if="editingDistrictId === row.district.id">
                                        <!-- Seat preview pill -->
                                        <span v-if="pendingAdd.size > 0 || pendingRemove.size > 0"
                                              class="text-xs px-2 py-0.5 rounded-full font-medium flex flex-col items-start"
                                              :class="!pendingValid ? 'bg-red-900 text-red-300'
                                                    : pendingFloor  ? 'bg-orange-900 text-orange-300'
                                                    :                 'bg-emerald-900 text-emerald-300'">
                                            <span>{{ fixedText(pendingFractionalTotal, 2) }} → {{ pendingSeats }} {{ t('c_legislature_pages.districts.seats_word', 'seats') }}
                                            <span v-if="!pendingValid"> {{ t('c_legislature_pages.districts.exceeds_9', '✗ exceeds 9') }}</span>
                                            <span v-else-if="pendingFloor"> {{ t('c_legislature_pages.districts.floor_flag', '⚑ floor') }}</span></span>
                                            <span v-if="suboptimalConfig &&
                                                        suboptimalConfig.d > 0 &&
                                                        !(pendingSeats >= suboptimalConfig.q &&
                                                          pendingSeats <= suboptimalConfig.q + (suboptimalConfig.r > 0 ? 1 : 0))"
                                                  class="text-[10px] text-gray-400 font-normal">
                                                {{ t('c_legislature_pages.districts.target_label', 'target:') }} {{ suboptimalConfig.q }}{{ suboptimalConfig.r > 0 ? '–' + (suboptimalConfig.q + 1) : '' }}
                                            </span>
                                        </span>
                                        <!-- Save -->
                                        <button @click="saveDistrictEdit(row.district.id)"
                                                :disabled="savingEdit || (pendingAdd.size === 0 && pendingRemove.size === 0) || !pendingValid"
                                                class="flex-1 px-2 py-1.5 rounded text-xs font-medium border transition-colors"
                                                :class="(pendingAdd.size > 0 || pendingRemove.size > 0) && !savingEdit && pendingValid
                                                    ? 'bg-emerald-700 border-emerald-600 text-white hover:bg-emerald-600'
                                                    : 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'">
                                            {{ savingEdit ? t('c_legislature_pages.districts.saving', 'Saving…') : t('c_legislature_pages.districts.save_count', { n: pendingAdd.size + pendingRemove.size }) }}
                                        </button>
                                        <button @click="cancelEdit"
                                                class="px-2 py-1.5 rounded text-xs border bg-gray-800 border-gray-700 text-gray-400 hover:text-white transition-colors">
                                            {{ t('c_legislature_pages.districts.cancel', 'Cancel') }}
                                        </button>
                                    </template>
                                    <!-- Drawn (geometry) district surfaced from a descendant leaf
                                         giant: member edit / disband live where the draw tools are —
                                         its own scope — so no affordances here, same as the map. -->
                                    <template v-else-if="row.district.method === 'drawn'">
                                        <span class="text-xs text-gray-300">{{ t('c_legislature_pages.districts.drawn_manage', 'Drawn district — manage it at its own scope.') }}</span>
                                    </template>
                                    <template v-else>
                                        <button @click.stop="startEdit(row.district.id)"
                                                class="px-2 py-1.5 rounded text-xs border bg-gray-800 border-gray-700 text-gray-400 hover:text-emerald-400 hover:border-emerald-700 transition-colors">
                                            {{ t('c_legislature_pages.districts.edit', '✏ Edit') }}
                                        </button>
                                        <button v-if="deletingDistrictId !== row.district.id"
                                                @click.stop="deletingDistrictId = row.district.id"
                                                class="px-2 py-1.5 rounded text-xs border bg-gray-800 border-gray-700 text-gray-300 hover:text-red-400 hover:border-red-700 transition-colors">
                                            {{ t('c_legislature_pages.districts.disband', '× Disband') }}
                                        </button>
                                        <template v-else>
                                            <button @click.stop="deleteDistrict(row.district.id)"
                                                    class="flex-1 px-2 py-1.5 rounded text-xs border bg-red-900 border-red-700 text-red-200 hover:bg-red-800 transition-colors">
                                                {{ t('c_legislature_pages.districts.confirm_disband', 'Confirm disband') }}
                                            </button>
                                            <button @click.stop="deletingDistrictId = null"
                                                    class="px-2 py-1.5 rounded text-xs border bg-gray-800 border-gray-700 text-gray-400 hover:text-white transition-colors">
                                                {{ t('c_legislature_pages.districts.cancel', 'Cancel') }}
                                            </button>
                                        </template>
                                    </template>
                                </div>

                                <!-- Members -->
                                <div v-for="member in row.district.members" :key="member.id"
                                     class="flex items-center gap-2 px-4 py-1.5 text-xs border-t border-gray-800/60"
                                     :class="pendingRemove.has(member.id) ? 'bg-red-900/20' : ''"
                                     @mouseenter="highlightJids([member.id])"
                                     @mouseleave="unhighlightJids([member.id])">
                                    <span class="text-gray-300 min-w-0 break-words flex-1">{{ member.name }}</span>
                                    <span class="text-gray-300 tabular-nums w-20 text-end shrink-0">{{ member.population > 0 ? formatPop(member.population) : '—' }}</span>
                                    <span class="tabular-nums w-12 text-end shrink-0"
                                          :class="member.fractional_seats > SEAT_CEILING ? 'text-red-400' : 'text-gray-400'">
                                        {{ fixedText(member.fractional_seats, 2) }}
                                    </span>
                                    <button v-if="isGiantChild(member) && member.child_count > 0"
                                            @click.stop="drillTo(member.id)"
                                            class="shrink-0 text-gray-300 hover:text-emerald-400 transition-colors"
                                            :title="t('c_legislature_pages.districts.drill_subdistricts', 'Drill into sub-districts')">▶</button>
                                    <button v-if="editingDistrictId === row.district.id"
                                            @click.stop="togglePendingRemove(member.id)"
                                            class="shrink-0 w-5 h-5 flex items-center justify-center rounded transition-colors"
                                            :class="pendingRemove.has(member.id)
                                                ? 'bg-red-700 text-white'
                                                : 'text-gray-300 hover:text-red-400 hover:bg-red-900/30'"
                                            :title="t('c_legislature_pages.districts.remove_from_district', 'Remove from district')">−</button>
                                </div>

                                <!-- Edit-mode pending adds -->
                                <div v-if="editingDistrictId === row.district.id && pendingAdd.size > 0"
                                     class="px-4 py-1 bg-yellow-900/20 border-t border-yellow-800/40">
                                    <div class="text-xs text-yellow-400 font-medium mb-1">{{ t('c_legislature_pages.districts.adding_count', { n: pendingAdd.size }) }}</div>
                                    <div v-for="jid in [...pendingAdd]" :key="jid"
                                         class="flex items-center gap-1 text-xs text-yellow-300 py-0.5">
                                        <span class="flex-1 min-w-0 break-words">{{ childrenRef.find(c => c.id === jid)?.name ?? jid }}</span>
                                        <button @click.stop="togglePendingAdd(jid)" class="text-yellow-600 hover:text-yellow-300">×</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Nested district row (from expandedNodes data — expandable to show members) -->
                        <div v-else-if="row.type === 'district' && row.nested"
                             class="border-b border-gray-800">
                            <!-- Header line -->
                            <div class="flex items-center gap-1 py-1.5 text-xs cursor-pointer hover:bg-gray-800/30 transition-colors"
                                 :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }"
                                 @click="toggleNestedDistrict(row.district.id)">
                                <span class="shrink-0 w-2 h-2 rounded-full me-0.5" :style="{ background: districtFillColor(row.district.color_index) }"></span>
                                <span class="font-mono text-gray-300 flex-1 min-w-0 break-words">{{ row.district.name ?? '' }}</span>
                                <span class="font-semibold w-12 text-end shrink-0"
                                      :class="row.district.fractional_seats < FLOOR_OVERRIDE ? 'text-amber-400' : seatClass(row.district.seats)"
                                      :title="row.district.fractional_seats < FLOOR_OVERRIDE ? t('c_legislature_pages.districts.floor_override_title', 'Floor override — fractional seats rounds below minimum without override') : undefined">{{ row.district.seats }}</span>
                                <span class="text-gray-300 tabular-nums w-20 text-end shrink-0">
                                    {{ (() => {
                                        const dp = row.district.population
                                        if (dp > 0) return formatPop(dp)
                                        const ms = (row.district.members ?? []).reduce((s, m) => s + m.population, 0)
                                        return ms > 0 ? formatPop(ms) : '—'
                                    })() }}
                                </span>
                                <span class="text-gray-300 tabular-nums w-12 text-end shrink-0">{{ fixedText(Number(row.district.fractional_seats), 2) }}</span>
                                <span class="text-gray-300 text-xs transition-transform w-4 text-center shrink-0"
                                      :class="expandedNestedDistricts[row.district.id] ? 'rotate-90' : ''">›</span>
                            </div>
                            <!-- Quality strip — same stats as top-level district rows -->
                            <div class="flex items-center gap-2 py-0.5 border-t border-gray-800/40 bg-gray-900/40 text-[10px] tabular-nums flex-wrap"
                                 :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }">
                                <span :style="{ color: devColor((() => {
                                    const frac = row.district.fractional_seats
                                    return row.district.seats > 0 ? (frac / row.district.seats - 1) * 100 : null
                                })()) }"
                                      :title="t('c_legislature_pages.districts.dev_deviation_title', 'Population deviation from ideal quota per seat')">
                                    {{ devLabel((() => {
                                        const frac = row.district.fractional_seats
                                        return row.district.seats > 0 ? (frac / row.district.seats - 1) * 100 : null
                                    })()) }}
                                </span>
                                <span class="text-gray-700">·</span>
                                <span :style="{ color: chrColor(row.district.convex_hull_ratio) }"
                                      :title="shapeLabel(row.district.convex_hull_ratio)">
                                    {{ t('c_legislature_pages.districts.col_chr', 'CHR') }} {{ chrLabel(row.district.convex_hull_ratio) }}
                                </span>
                                <span class="text-gray-700">·</span>
                                <span :style="{ color: contigColor(row.district.is_contiguous) }"
                                      :title="row.district.is_contiguous === true ? t('c_legislature_pages.districts.contig_yes_title', 'Contiguous') : row.district.is_contiguous === false ? t('c_legislature_pages.districts.contig_no_title', 'Non-contiguous') : t('c_legislature_pages.districts.not_yet_computed_title', 'Not yet computed')">
                                    {{ contigLabel(row.district.is_contiguous) }}
                                </span>
                                <span class="text-gray-700">·</span>
                                <span :style="{ color: integrityColor(row.district.has_integrity) }"
                                      :title="row.district.has_integrity === true ? t('c_legislature_pages.districts.integrity_yes_title', 'Drawn along admin boundaries') : row.district.has_integrity === false ? t('c_legislature_pages.districts.integrity_no_title', 'Leaf giant — requires manual line-drawing') : t('c_legislature_pages.districts.not_computed_title', 'Not computed')">
                                    {{ integrityLabel(row.district.has_integrity) }}
                                </span>
                            </div>
                        </div>

                        <!-- Expandable node (formerly "giant") row -->
                        <div v-else-if="row.type === 'giant'"
                             class="border-b border-gray-800 flex items-center gap-1 py-2 text-xs cursor-pointer hover:bg-gray-800/30 transition-colors"
                             :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }"
                             @click="toggleExpand(row.giant.id)"
                             @mouseenter="highlightJids([row.giant.id])"
                             @mouseleave="unhighlightJids([row.giant.id])">
                            <span class="shrink-0 w-2.5 h-2.5 rounded-full bg-gray-600 me-0.5"></span>
                            <span class="text-gray-400 flex-1 min-w-0 break-words">{{ row.giant.name }}</span>
                            <!-- Giant status: progress indicator + inherited child flags -->
                            <span class="shrink-0 flex items-center gap-0.5 leading-none">
                                <span class="text-[10px] tabular-nums font-semibold"
                                      :class="giantStatusCache.get(row.giant.id)?.clean        ? 'text-emerald-400'
                                            : giantStatusCache.get(row.giant.id)?.overage      ? 'text-red-400'
                                            : giantStatusCache.get(row.giant.id)?.progress === 'partial' ? 'text-amber-400'
                                            : 'text-gray-300'"
                                      :title="giantStatusCache.get(row.giant.id)?.clean               ? t('c_legislature_pages.districts.giant_clean_title', 'All sub-districts complete, no issues')
                                            : giantStatusCache.get(row.giant.id)?.progress === 'undistricted' ? t('c_legislature_pages.districts.giant_none_title', 'No sub-districts yet')
                                            : giantStatusCache.get(row.giant.id)?.progress === 'partial'
                                                ? t('c_legislature_pages.districts.giant_partial_title', { count: giantStatusCache.get(row.giant.id)?.budget, assigned: giantStatusCache.get(row.giant.id)?.assigned, budget: giantStatusCache.get(row.giant.id)?.budget })
                                            : t('c_legislature_pages.districts.giant_full_title', { budget: giantStatusCache.get(row.giant.id)?.budget })">
                                    {{ giantStatusCache.get(row.giant.id)?.clean               ? '✓'
                                     : giantStatusCache.get(row.giant.id)?.progress === 'undistricted' ? '○'
                                     : `${giantStatusCache.get(row.giant.id)?.assigned}/${giantStatusCache.get(row.giant.id)?.budget}` }}
                                </span>
                                <span v-if="giantStatusCache.get(row.giant.id)?.overage"
                                      class="text-red-400 text-[10px]"
                                      :title="t('c_legislature_pages.districts.giant_overage_title', 'Child districts exceed apportioned budget')">⛔</span>
                                <span v-if="giantStatusCache.get(row.giant.id)?.incomplete"
                                      class="text-amber-300 text-[10px]"
                                      :title="t('c_legislature_pages.districts.giant_incomplete_title', 'Unassigned compositable children within this scope')">…</span>
                            </span>
                            <span class="tabular-nums w-12 text-end shrink-0"
                                  :class="seatClass(seatsOf(row.giant))">{{ seatsOf(row.giant) }}</span><!-- Seats -->
                            <span class="text-gray-400 tabular-nums w-20 text-end shrink-0">{{ row.giant.population > 0 ? formatPop(row.giant.population) : '—' }}</span><!-- Population -->
                            <span class="text-gray-300 tabular-nums w-12 text-end shrink-0">{{ fixedText(row.giant.fractional_seats, 2) }}</span>
                            <span class="text-gray-300 text-xs transition-transform w-4 text-center shrink-0"
                                  :class="expandedNodes[row.giant.id] ? 'rotate-90' : ''">›</span>
                            <button @click.stop="drillTo(row.giant.id)"
                                    class="shrink-0 text-gray-300 hover:text-emerald-400 transition-colors"
                                    :title="t('c_legislature_pages.districts.navigate_scope', 'Navigate into this scope (change map view)')">▶</button>
                        </div>

                        <!-- Loading indicator -->
                        <div v-else-if="row.type === 'loading'"
                             class="border-b border-gray-800 py-2 text-xs text-gray-300 italic"
                             :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }">
                            {{ t('c_legislature_pages.districts.loading', 'loading…') }}
                        </div>

                        <!-- Drawn-group header: surfaced drawn districts whose giant has
                             no top-level row here nest under this label (2026-08-28). -->
                        <div v-else-if="row.type === 'drawn-group'"
                             class="border-b border-gray-800 py-1.5 text-[11px] uppercase tracking-wide text-gray-300"
                             :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }">
                            {{ t('c_legislature_pages.districts.drawn_group', { name: row.name }) }}
                        </div>

                        <!-- Member jurisdiction row (from expanded nested district) -->
                        <div v-else-if="row.type === 'member'"
                             class="border-b border-gray-800/60 flex items-center gap-1 py-1 text-xs"
                             :style="{ paddingLeft: (12 + row.depth * 14) + 'px' }">
                            <span class="shrink-0 w-2 h-2 rounded-full bg-gray-700 me-0.5"></span>
                            <span class="text-gray-400 flex-1 min-w-0 break-words">{{ row.member.name }}</span>
                            <span class="w-12 shrink-0"></span><!-- Seats placeholder -->
                            <span class="text-gray-300 tabular-nums w-20 text-end shrink-0">
                                {{ row.member.population > 0 ? formatPop(row.member.population) : '—' }}
                            </span>
                            <span class="w-12 shrink-0"></span><!-- Rep placeholder -->
                            <button v-if="row.member.child_count > 0"
                                    @click.stop="drillTo(row.member.id)"
                                    class="w-4 text-center text-gray-300 hover:text-emerald-400 transition-colors shrink-0"
                                    :title="t('c_legislature_pages.districts.drill_subdistricts', 'Drill into sub-districts')">▶</button>
                            <span v-else class="w-4 shrink-0"></span>
                        </div>

                    </template>

                    <!-- ── Unassigned (compositable) ── -->
                    <div v-if="unassignedAssignable.length > 0" ref="unassignedSectionEl" class="border-t-2 border-gray-700">
                        <div class="px-3 py-2 flex items-center justify-between border-b border-gray-800 bg-gray-900/70 sticky top-0 z-10">
                            <!-- Left: ✕ cancel (draw mode only) + label — ✕ is on the LEFT so it
                                 can never spatially collide with the right-aligned + New button -->
                            <div class="flex items-center gap-1.5 min-w-0">
                                <button v-if="editingDistrictId === 'new'"
                                        @click.stop="cancelEdit"
                                        class="shrink-0 px-1.5 py-0.5 rounded border border-gray-600 bg-gray-800
                                               text-gray-400 hover:text-white hover:border-gray-400 transition-colors
                                               text-xs leading-none">
                                    ✕
                                </button>
                                <span class="text-xs font-semibold text-amber-400 min-w-0 break-words">
                                    {{ t('c_legislature_pages.districts.unassigned_count', { n: unassignedAssignable.length }) }}
                                </span>
                            </div>
                            <!-- Right: seat pill + Create button (draw mode) OR + New (browse) -->
                            <template v-if="editingDistrictId === 'new'">
                                <div class="flex items-center gap-1 flex-wrap justify-end shrink-0">
                                    <!-- Seat preview pill in new-district mode -->
                                    <span v-if="pendingAdd.size > 0"
                                          class="text-xs px-2 py-0.5 rounded-full font-medium flex flex-col items-start"
                                          :class="!pendingValid ? 'bg-red-900 text-red-300'
                                                : pendingFloor  ? 'bg-orange-900 text-orange-300'
                                                :                 'bg-emerald-900 text-emerald-300'">
                                        <span>{{ fixedText(pendingFractionalTotal, 2) }} → {{ pendingSeats }} {{ t('c_legislature_pages.districts.seats_word', 'seats') }}
                                        <span v-if="!pendingValid"> ✗</span>
                                        <span v-else-if="pendingFloor"> ⚑</span></span>
                                        <span v-if="suboptimalConfig &&
                                                    suboptimalConfig.d > 0 &&
                                                    !(pendingSeats >= suboptimalConfig.q &&
                                                      pendingSeats <= suboptimalConfig.q + (suboptimalConfig.r > 0 ? 1 : 0))"
                                              class="text-[10px] text-gray-400 font-normal">
                                            {{ t('c_legislature_pages.districts.target_label', 'target:') }} {{ suboptimalConfig.q }}{{ suboptimalConfig.r > 0 ? '–' + (suboptimalConfig.q + 1) : '' }}
                                        </span>
                                    </span>
                                    <button @click="createDistrictFromPending"
                                            :disabled="pendingAdd.size === 0 || savingEdit || !pendingValid"
                                            class="px-2 py-1 rounded text-xs border transition-colors"
                                            :class="pendingAdd.size > 0 && !savingEdit && pendingValid
                                                ? 'bg-emerald-700 border-emerald-600 text-white hover:bg-emerald-600'
                                                : 'bg-gray-800 border-gray-700 text-gray-300 cursor-not-allowed'">
                                        {{ savingEdit ? t('c_legislature_pages.districts.creating', 'Creating…') : t('c_legislature_pages.districts.create_count', { n: pendingAdd.size }) }}
                                    </button>
                                </div>
                            </template>
                            <div v-else class="flex items-center gap-1 shrink-0">
                                <button @click="startNewDistrict"
                                        class="px-2 py-1 rounded text-xs border bg-gray-800 border-gray-700 text-gray-400 hover:text-emerald-400 hover:border-emerald-700 transition-colors">
                                    {{ t('c_legislature_pages.districts.new_district', '+ New') }}
                                </button>
                            </div>
                        </div>

                        <div v-for="child in unassignedAssignable" :key="child.id"
                             class="flex items-center gap-2 px-3 py-1.5 text-xs border-b border-gray-800/60 transition-colors cursor-pointer"
                             :class="[
                                 pendingAdd.has(child.id) ? 'bg-yellow-900/30' : 'hover:bg-gray-800/40',
                             ]"
                             @click="handleUnassignedClick(child, true)"
                             @mouseenter="highlightJids([child.id])"
                             @mouseleave="unhighlightJids([child.id])">
                            <span class="shrink-0 w-2 h-2 rounded-full transition-colors"
                                  :class="pendingAdd.has(child.id) ? 'bg-yellow-400' : 'bg-gray-700'"></span>
                            <span class="flex-1 min-w-0 break-words text-gray-300">{{ child.name }}</span>
                            <span class="text-gray-300 tabular-nums shrink-0">{{ formatPop(child.population) }}</span>
                            <span class="tabular-nums shrink-0 text-gray-300">
                                {{ fixedText(child.fractional_seats, 2) }}
                            </span>
                        </div>
                    </div>

                    <!-- All assigned notice -->
                    <div v-if="unassignedAssignable.length === 0 && districtsRef.length > 0"
                         class="px-4 py-3 text-xs text-emerald-400 text-center italic">
                        {{ t('c_legislature_pages.districts.all_assigned', 'All compositable jurisdictions assigned ✓') }}
                    </div>
                    </template><!-- end composite-scope list (v-else of the drawn list) -->
                    </div><!-- end scrollable content area -->
                </div><!-- end districts tab flex-col -->

                <!-- Work row W-0931: the list way to move a child place between districts, with buttons and keys. -->
                <details v-if="hasListEditor" class="lm-listedit lm-listedit--dark">
                    <summary class="lm-listedit-open">{{ t('c_personal.dle_title') }}</summary>
                    <DistrictListEditor dark :districts="districtsRef" :limits="props.constitutional" :busy="savingEdit"
                                        @move="moveByList" @show="showListDistrict" />
                </details>

            </aside>

            <!-- Read-only panel for a phone, a tablet, a television and a car screen:
                 the same map, a short header and a list. No editor is drawn here.
                 This is a matter of layout only. The server checks every write itself. -->
            <aside v-else class="lm-readonly" :aria-label="t('c_personal.mro_panel_label')">
                <div class="lm-readonly-head">
                    <div class="lm-readonly-kicker">{{ $t('places.legislative_maps') }} · {{ $t('places.district_map') }}</div>
                    <h1 class="lm-readonly-title">{{ scope.name }}</h1>
                    <nav v-if="ancestors.length > 1" class="lm-readonly-trail" :aria-label="t('c_personal.mro_trail_label')">
                        <template v-for="(anc, i) in ancestors" :key="anc.id">
                            <a v-if="i < ancestors.length - 1" href="#" @click.prevent="drillTo(anc.id)">{{ anc.name }}</a>
                            <span v-else class="lm-readonly-here">{{ anc.name }}</span>
                            <span v-if="i < ancestors.length - 1" aria-hidden="true">›</span>
                        </template>
                    </nav>
                    <dl class="lm-readonly-stats">
                        <div><dt>{{ t('c_personal.mro_stat_seats') }}</dt><dd>{{ localeFmt.number(scope_seats ?? 0) }}</dd></div>
                        <div><dt>{{ t('c_personal.mro_stat_districts') }}</dt><dd>{{ districtsRef.length }}</dd></div>
                        <div><dt>{{ t('c_personal.mro_stat_chamber') }}</dt><dd>{{ localeFmt.number(legislatureSeats) }}</dd></div>
                    </dl>
                    <p v-if="props.active_map?.name" class="lm-readonly-map">{{ t('c_personal.mro_map_name', { name: props.active_map.name }) }}</p>
                    <a v-if="isRootScope && hasChildren" class="lm-readonly-link"
                       :href="`/legislatures/${legislature.slug ?? legislature.id}/panels`">
                        {{ t('c_legislature_pages.districts.view_panels', 'View Legislative Panels →') }}
                    </a>
                    <a v-if="legislature.chamber_seated" class="lm-readonly-link"
                       :href="`/legislatures/${legislature.id}/chamber`">
                        {{ t('c_legislature_pages.districts.chamber_link', 'Chamber →') }}
                    </a>
                    <p class="lm-readonly-note">{{ t('c_personal.mro_desk_note') }}</p>
                </div>
                <ReadOnlyMapList class="lm-readonly-list"
                                 :rows="readOnlyRows"
                                 :title="t('c_personal.mro_districts_title')"
                                 :empty-text="mapLoading ? t('c_personal.mro_loading') : t('c_personal.mro_empty')"
                                 :selected-id="readOnlySelectedId"
                                 :arrow-keys="mapTools.arrowKeyList"
                                 :open-label="t('c_personal.mro_open')"
                                 @focus="focusReadOnlyRow"
                                 @open="openReadOnlyRow" />
                <!-- Work row W-0931: the same list editor on a tablet and a television. The node checks every move. -->
                <details v-if="hasListEditor" class="lm-listedit">
                    <summary class="lm-listedit-open">{{ t('c_personal.dle_title') }}</summary>
                    <DistrictListEditor :districts="districtsRef" :limits="props.constitutional" :busy="savingEdit"
                                        @move="moveByList" @show="showListDistrict" />
                </details>
            </aside>

            <!-- ══ Right panel: map ════════════════════════════════════ -->
            <div class="lm-mapwrap flex-1 flex flex-col min-w-0 relative">
                <!-- Map loading indicator — circular progress ring -->
                <div v-if="mapLoading"
                     class="absolute inset-0 z-[1000] flex items-center justify-center pointer-events-none">
                    <div class="relative w-24 h-24 drop-shadow-xl">
                        <svg viewBox="0 0 80 80" class="w-full h-full -rotate-90">
                            <!-- Track -->
                            <circle cx="40" cy="40" r="34" fill="none"
                                    stroke="#1e293b" stroke-width="7"/>
                            <!-- Filling arc — driven by mapLoadPercent (accurate or soft-curve) -->
                            <circle v-if="mapLoadPercent > 0"
                                    cx="40" cy="40" r="34" fill="none"
                                    stroke="#60a5fa" stroke-width="7" stroke-linecap="round"
                                    stroke-dasharray="213.63"
                                    :stroke-dashoffset="213.63 * (1 - mapLoadPercent / 100)"
                                    style="transition: stroke-dashoffset 0.4s ease-out"/>
                            <!-- Spinning arc — shown only before the first byte arrives -->
                            <circle v-else
                                    cx="40" cy="40" r="34" fill="none"
                                    stroke="#60a5fa" stroke-width="7" stroke-linecap="round"
                                    stroke-dasharray="60 153.63"
                                    class="animate-spin"
                                    style="transform-box: fill-box; transform-origin: center; animation-duration: 1.2s"/>
                        </svg>
                        <!-- Centre label -->
                        <div class="absolute inset-0 flex items-center justify-center">
                            <span v-if="mapLoadPercent > 0"
                                  class="text-white text-sm font-bold tabular-nums leading-none">
                                {{ percentText(mapLoadPercent) }}
                            </span>
                            <span v-else class="text-blue-400 text-lg leading-none">…</span>
                        </div>
                    </div>
                </div>


                <!-- ── Map area: inner wrapper gives a fresh positioning context  ──
                     All absolute overlays (label buttons, edit hint, status toast,
                     rubber-band) are anchored to this div, not to the outer panel.
                     This means "top-3 right-3" always means "inside the map area",
                     regardless of whether the wizard bar is showing above it. -->
                <div class="lm-mapside flex-1 relative flex flex-col min-w-0 overflow-hidden">

                <!-- Work row W-0932: the map is a named region. The name holds the place and the kind of map. -->
                <div id="legislature-map" class="w-full flex-1" role="region" :aria-label="t('c_personal.dmap_districts', { place: scope.name })"></div>
                <!-- Phase H — split-line draw hint (on the map, where the action is). -->
                <div v-if="drawMode && drawMethod === 'split'"
                     class="absolute top-3 left-1/2 -translate-x-1/2 z-[900] pointer-events-none">
                    <div class="px-3 py-1.5 rounded-full bg-amber-600/95 text-white text-xs font-medium shadow-lg whitespace-nowrap">
                        ✂️ {{ splitHint }}
                    </div>
                </div>

                <!-- Phase 5c — mobile draw bar: on the portrait stack the sidebar sits below
                     the map, so the draw controls move into a fixed thumb-height bar. Same
                     refs and functions as the sidebar panel — this is a mirror, not a fork.
                     Teleported so `fixed` anchors to the visual viewport. -->
                <Teleport to="body">
                    <div v-if="showMobileDrawBar"
                         class="fixed inset-x-0 bottom-0 z-[1300] border-t border-amber-800 bg-gray-950/95 backdrop-blur px-2 pt-2 text-xs"
                         style="padding-bottom: calc(0.5rem + env(safe-area-inset-bottom, 0px))">
                        <div class="flex items-stretch gap-1.5">
                            <div class="inline-flex rounded overflow-hidden border border-amber-800">
                                <button class="px-3 min-h-[44px]"
                                        :class="drawMethod === 'split' ? 'bg-amber-600 text-white' : 'text-amber-300'"
                                        @click="setDrawMethod('split')">{{ t('c_legislature_pages.districts.split_mobile', '📏 Split') }}</button>
                                <button class="px-3 min-h-[44px]"
                                        :class="drawMethod === 'polygon' ? 'bg-amber-600 text-white' : 'text-amber-300'"
                                        @click="setDrawMethod('polygon')">{{ t('c_legislature_pages.districts.polygon', '✏️ Polygon') }}</button>
                            </div>
                            <button v-if="undoStack.length"
                                    class="px-3 min-h-[44px] rounded border border-gray-700 bg-gray-800/80 text-gray-300 disabled:opacity-60"
                                    :disabled="undoBusy || !canDraw"
                                    @click="undoLastCommit">{{ undoBusy ? t('c_legislature_pages.districts.undoing', 'Undoing…') : t('c_legislature_pages.districts.undo_short', '↩ Undo') }}</button>
                            <button class="ms-auto px-3 min-h-[44px] rounded bg-gray-700 text-gray-200"
                                    @click="exitDrawMode">{{ t('c_legislature_pages.districts.done', 'Done') }}</button>
                        </div>

                        <template v-if="drawMethod === 'split'">
                            <div v-if="splitSides" class="flex items-center gap-1.5 mt-1.5 overflow-x-auto">
                                <span v-for="(s, i) in splitSides.sides" :key="i"
                                      class="px-2 py-1 rounded whitespace-nowrap tabular-nums"
                                      :class="s.in_band ? 'bg-emerald-950/70 text-emerald-300' : 'bg-red-950/70 text-red-300'">
                                    {{ i === 0 ? 'A' : 'B' }} · {{ formatPop(s.population) }} · {{ t('c_legislature_pages.districts.seats_n', { n: s.implied_seats }, s.implied_seats) }}
                                </span>
                            </div>
                            <div v-else class="mt-1.5 text-amber-300/80">{{ splitHint }}</div>
                            <div v-if="splitSides" class="flex items-stretch gap-1.5 mt-1.5">
                                <button class="flex-1 min-h-[44px] px-2 rounded border border-amber-700 bg-amber-900/40 text-amber-200 disabled:opacity-60"
                                        :disabled="snapBusy || drawBusy"
                                        @click="snapToBalance">{{ snapBusy ? t('c_legislature_pages.districts.balancing', 'Balancing…') : t('c_legislature_pages.districts.snap_balance', '⚖ Snap to balance') }}</button>
                                <button class="flex-1 min-h-[44px] px-2 rounded text-white"
                                        :class="(splitCommitReady && !drawBusy && !snapBusy && canDraw) ? 'bg-emerald-600' : 'bg-gray-700 opacity-70'"
                                        :disabled="!splitCommitReady || drawBusy || snapBusy || !canDraw"
                                        @click="commitSplit">{{ drawBusy ? t('c_legislature_pages.districts.saving', 'Saving…') : (splitCommitReady ? t('c_legislature_pages.districts.commit_short', 'Commit') : t('c_legislature_pages.districts.out_of_band_short', 'Out of band')) }}</button>
                            </div>
                        </template>
                        <template v-else>
                            <div v-if="drawProbe" class="flex items-center gap-1.5 mt-1.5 overflow-x-auto">
                                <span class="px-2 py-1 rounded bg-gray-800 text-gray-200 whitespace-nowrap tabular-nums">{{ formatPop(drawProbe.population) }} · {{ t('c_legislature_pages.districts.seats_n', { n: drawProbe.implied_seats }, drawProbe.implied_seats) }}</span>
                                <span class="px-2 py-1 rounded whitespace-nowrap" :class="drawProbe.in_band ? 'bg-emerald-950/70 text-emerald-300' : 'bg-red-950/70 text-red-300'">{{ drawProbe.in_band ? t('c_legislature_pages.districts.band_yes', '✓ band') : t('c_legislature_pages.districts.band_no', '✕ band') }}</span>
                                <span class="px-2 py-1 rounded whitespace-nowrap" :class="drawProbe.contiguous ? 'bg-emerald-950/70 text-emerald-300' : 'bg-red-950/70 text-red-300'">{{ drawProbe.contiguous ? t('c_legislature_pages.districts.probe_contiguous', '✓ contiguous') : t('c_legislature_pages.districts.probe_split', '✕ split') }}</span>
                                <span class="px-2 py-1 rounded whitespace-nowrap" :class="drawProbe.within_giant ? 'bg-emerald-950/70 text-emerald-300' : 'bg-red-950/70 text-red-300'">{{ drawProbe.within_giant ? t('c_legislature_pages.districts.probe_inside', '✓ inside') : t('c_legislature_pages.districts.probe_outside', '✕ outside') }}</span>
                                <span v-if="drawProbe.clipped" class="px-2 py-1 rounded bg-amber-950/70 text-amber-300 whitespace-nowrap">{{ t('c_legislature_pages.districts.trimmed_boundary', '✂ trimmed to boundary') }}</span>
                            </div>
                            <div v-else class="mt-1.5 text-amber-300/80">{{ t('c_legislature_pages.districts.polygon_hint', 'Draw a polygon with the ▢ tool (top-left, under zoom). Vertices snap to the giant\'s outline and drawn-district borders — hold Alt to disable.') }}</div>
                            <button v-if="districtsRef.length > 0"
                                    class="w-full min-h-[44px] px-2 rounded border border-amber-700 bg-amber-900/40 text-amber-200 mt-1.5 disabled:opacity-60"
                                    :disabled="remainderBusy || drawBusy"
                                    @click="fillRemainder">{{ remainderBusy ? t('c_legislature_pages.districts.filling', 'Filling…') : t('c_legislature_pages.districts.fill_remainder', '▣ Fill remainder') }}</button>
                            <button v-if="drawProbe"
                                    class="w-full min-h-[44px] px-2 rounded text-white mt-1.5"
                                    :class="(drawCommitReady && !drawBusy && canDraw) ? 'bg-emerald-600' : 'bg-gray-700 opacity-70'"
                                    :disabled="!drawCommitReady || drawBusy || !canDraw"
                                    @click="commitDraw">{{ drawBusy ? t('c_legislature_pages.districts.saving', 'Saving…') : t('c_legislature_pages.districts.commit_district', 'Commit district') }}</button>
                        </template>
                        <div v-if="drawError" class="mt-1 text-red-400">{{ drawError }}</div>
                    </div>
                </Teleport>
                <!-- Rubber-band selection overlay (drag-select mode) -->
                <div ref="rubberBandEl"
                     class="rubber-band"
                     style="display:none; left:0; top:0; width:0; height:0;"></div>

                <!-- Label toggle buttons -->
                <div class="lm-map-buttons absolute top-3 right-3 z-[1001] flex flex-col gap-1">
                    <button @click="toggleSeatsLabels"
                            class="px-2 py-1 rounded text-xs border transition-colors"
                            :class="showSeatsLabels
                                ? 'bg-indigo-700 border-indigo-500 text-white'
                                : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                            :title="t('c_legislature_pages.districts.toggle_seats', 'Toggle seat count labels')">
                        {{ t('c_legislature_pages.districts.col_seats', 'Seats') }}
                    </button>
                    <button @click="toggleMembersLabels"
                            class="px-2 py-1 rounded text-xs border transition-colors"
                            :class="showMembersLabels
                                ? 'bg-emerald-700 border-emerald-500 text-white'
                                : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                            :title="t('c_legislature_pages.districts.toggle_pop', 'Toggle population & fractional seats labels')">
                        {{ t('c_legislature_pages.districts.col_pop', 'Pop') }}
                    </button>
                    <button @click="toggleNameLabels"
                            class="px-2 py-1 rounded text-xs border transition-colors"
                            :class="showNameLabels
                                ? 'bg-violet-700 border-violet-500 text-white'
                                : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                            :title="t('c_legislature_pages.districts.toggle_names', 'Toggle district name labels')">
                        {{ t('c_legislature_pages.districts.toggle_names_btn', 'Districts') }}
                    </button>
                    <button @click="toggleJurisdictionLabels"
                            class="px-2 py-1 rounded text-xs border transition-colors"
                            :class="showJurisdictionLabels
                                ? 'bg-teal-700 border-teal-500 text-white'
                                : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                            :title="t('c_legislature_pages.districts.toggle_jurs', 'Toggle jurisdiction name labels')">
                        {{ t('c_legislature_pages.districts.toggle_jurs_btn', 'Places') }}
                    </button>
                    <button @click="toggleStatsLabels"
                            class="px-2 py-1 rounded text-xs border transition-colors"
                            :class="showStatsLabels
                                ? 'bg-rose-700 border-rose-500 text-white'
                                : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                            :title="t('c_legislature_pages.districts.toggle_stats', 'Toggle per-district quality stats (CHR · contiguity)')">
                        {{ t('c_legislature_pages.districts.toggle_stats_btn', 'Stats') }}
                    </button>
                    <button @click="toggleRaster"
                            class="px-2 py-1 rounded text-xs border transition-colors"
                            :class="showRaster
                                ? 'bg-amber-700 border-amber-500 text-white'
                                : 'bg-gray-900/80 border-gray-700 text-gray-200 hover:text-white hover:border-gray-500'"
                            :title="t('c_legislature_pages.districts.toggle_raster', 'Toggle WorldPop population heatmap underlay')">
                        {{ t('c_legislature_pages.districts.toggle_raster_btn', 'Raster') }}
                    </button>
                </div>

                <!-- Raster loading banner — shown while tile fetches are in flight. -->
                <div v-if="rasterLoading"
                     class="absolute top-3 left-3 z-[1001] px-2 py-1 rounded text-[11px]
                            bg-amber-900/80 border border-amber-700 text-amber-100 pointer-events-none">
                    {{ t('c_legislature_pages.districts.loading_raster', 'Loading raster…') }}
                </div>

                <!-- Edit mode hint overlay -->
                <div v-if="editingDistrictId"
                     class="absolute top-3 left-1/2 -translate-x-1/2 z-[1001] flex items-center gap-2 px-3 py-1.5 rounded text-xs font-medium
                            bg-gray-900/90 border border-gray-700 text-gray-300 whitespace-nowrap">
                    <span class="pointer-events-none">
                        <template v-if="isSpaceHeld">
                            <span class="text-cyan-400">{{ t('c_legislature_pages.districts.pan_mode', 'Pan mode') }}</span> {{ t('c_legislature_pages.districts.pan_release', '— release') }} <kbd class="bg-gray-700 px-0.5 rounded text-[10px]">{{ t('c_legislature_pages.districts.key_space', 'Space') }}</kbd>{{ tail(t('c_legislature_pages.districts.pan_resume', 'to resume select')) }}
                        </template>
                        <template v-else>
                            <span class="text-blue-400">{{ t('c_legislature_pages.districts.hint_drag', 'Drag') }}</span> {{ t('c_legislature_pages.districts.hint_to_add', 'to add ·') }}
                            <span class="text-blue-300">{{ t('c_legislature_pages.districts.hint_shift_drag', 'Shift+drag') }}</span> {{ t('c_legislature_pages.districts.hint_incl_assigned', 'incl. assigned ·') }}
                            <span class="text-red-400">{{ t('c_legislature_pages.districts.hint_ctrl_drag', 'Ctrl+drag') }}</span> {{ t('c_legislature_pages.districts.hint_to_remove', 'to remove ·') }}
                            <span class="text-gray-300">{{ t('c_legislature_pages.districts.hint_hold', 'hold') }}</span> <kbd class="bg-gray-700 px-0.5 rounded text-[10px]">{{ t('c_legislature_pages.districts.key_space', 'Space') }}</kbd> <span class="text-gray-300">{{ t('c_legislature_pages.districts.hint_to_pan', 'to pan') }}</span>
                        </template>
                    </span>
                    <button @click.stop="cancelEdit"
                            @mousedown.stop
                            @mouseup.stop
                            class="shrink-0 px-1.5 py-0.5 rounded border border-gray-600 bg-gray-800 text-gray-400 hover:text-white hover:border-gray-400 transition-colors leading-none">
                        ✕
                    </button>
                </div>

                <!-- Status toast -->
                <transition name="fade">
                    <div v-if="statusMsg" role="status"
                         class="absolute bottom-10 left-1/2 -translate-x-1/2 z-[1001] px-4 py-2 rounded text-xs font-medium shadow-lg"
                         :class="statusMsg.type === 'error'
                             ? 'bg-red-900 border border-red-700 text-red-200'
                             : 'bg-emerald-900 border border-emerald-700 text-emerald-200'">
                        {{ statusMsg.text }}
                    </div>
                </transition>

                <!-- A map layer that did not load. The message stays until the layer is drawn. The status
                     box is always in the page, so a screen reader hears the text when it comes. -->
                <div role="status" class="absolute bottom-24 start-3 z-[1001] max-w-xs">
                    <div v-if="layersMissing.length"
                         class="flex flex-col items-start gap-2 px-3 py-2 rounded text-sm shadow-lg bg-gray-900 border border-gray-700 text-gray-200">
                        <span v-if="layersMissing.includes('children')">{{ t('c_legislature_pages.districts.layer_missing_children', 'The places of this map are not loaded yet.') }}</span>
                        <span v-if="layersMissing.includes('revealed')">{{ t('c_legislature_pages.districts.layer_missing_revealed', 'The districts inside the large places are not loaded yet. The box is still working on them.') }}</span>
                        <button type="button" class="px-3 min-h-[44px] rounded border border-gray-600 bg-gray-800 text-gray-200"
                                :aria-disabled="layerBusy" @click="retryMissingLayers">
                            {{ layerBusy ? t('c_personal.mro_loading') : t('c_legislature_pages.districts.layer_try_again', 'Try again') }}
                        </button>
                    </div>
                </div>
                </div><!-- end inner map area wrapper -->
            </div>
        </div>
</template>

<script setup>import HelpBox from '@/Components/Ui/HelpBox.vue';import { useLocaleFormat } from '@/composables/useLocaleFormat';
const localeFmt = useLocaleFormat();
/**
 * Legislature/Districts — THE district mapper, extracted VERBATIM from the
 * Legislature/Show monolith (mockups-v3-wiring Phase 3e). The lm-split
 * machine — 24rem sidebar (map selector, quality metrics, autoseed +
 * mass-ops, district list) and the Leaflet pane (worldCopyJump, ±360°
 * clones, dynamic minZoom, maxBounds, Protomaps basemap, WorldPop raster
 * toggle) — moved here unchanged. Only the shell (AppShellV2) and the two
 * page-URL builders (now /legislatures/{slug}/districts) differ from the
 * pre-split file. Deep full-screen integration is Phase 5, NOT this pass.
 */
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { csrfHeaders } from '@/lib/csrf'
import AppShellV2 from '@/Layouts/AppShellV2.vue'
import ReadOnlyMapList from '@/Components/Legislature/ReadOnlyMapList.vue'
import DistrictListEditor from '@/Components/Legislature/DistrictListEditor.vue'
import { moveRequest } from '@/lib/districtMoves.js'
import { mapToolsFor } from '@/Components/Legislature/mapTools'
import { useDeviceMode } from '@/lib/deviceMode'
import { fetchShapePages, shapeCanvasRenderer } from '@/lib/districtShapes'
import { LATE_LAYER_MS, layerRetryDelay, missingLayers } from '@/lib/layerRetry'
import { webBackgroundInsteadOfLocal, webBackgroundForMissingLocal, backgroundFileFor, BASEMAP_CREDIT } from '@/lib/protomapsBasemap.js'
import L from 'leaflet'
import { attachMapRemote, mapRemoteWords } from '@/lib/mapRemote'
import { MAP_STEPS, attachLabelRoom, floorZoom, labelOn, nameSpot, openingBounds } from '@/lib/mapView'
import { nameZoomButtons } from '@/lib/mapWords.js'
import { tail } from '@/lib/joinText.js'
import { compactText, fixedText, percentText } from '@/lib/numberText.js';
import 'leaflet/dist/leaflet.css'
import '@/lib/leafletDraw'
import 'leaflet-draw/dist/leaflet.draw.css'

// Map tool: full chrome + flush main (the Leaflet sizing contract — flex
// column, no padding, overflow hidden; the setup banner stays shrink-0 and
// .lm-split takes flex-1, exactly as under the legacy AppLayout).
defineOptions({
    layout: (h, page) => h(AppShellV2, { variant: 'flush' }, () => page),
})

const { t } = useI18n()

// Which tools this screen shows. The editors show in the desktop mode only; every
// other mode gets the read-only map with a list. This hides tools, it grants nothing:
// the server checks every write itself.
const { mode: deviceMode } = useDeviceMode()
const mapTools   = computed(() => mapToolsFor(deviceMode.value))
const hasEditors = computed(() => mapTools.value.editors)

// ── Props ─────────────────────────────────────────────────────────────────────
const props = defineProps({
    legislature: Object,  // { id, type_a_seats, type_b_seats, status }
    scope: Object,        // { id, name, adm_level, population }
    scope_seats: Number,  // rounded entitlement at this drill-down level (e.g. 86 for USA)
    ancestors: Array,     // [{ id, name }, ...] root → scope
    // ── Deferred props (Inertia v2 Inertia::defer) ─────────────────────────
    // These arrive in a partial-reload AFTER the page mounts. Initial render
    // returns the cheap header/scope/maps props above; Vue mounts immediately
    // and shows skeleton states for the heavy data below. Defaults make
    // templates not crash on the undefined-until-loaded interval.
    children:  { type: Array, default: () => [] },     // [{ id, name, population, fractional_seats, district_id, district_seats, child_count }]
    districts: { type: Array, default: () => [] },     // [{ id, seats, floor_override, status, color_index, district_number, name, members:[...] }]
    quota:     { type: Number, default: 0 },
    flags: { type: Object, default: () => ({ cap: null, floor_exceptions: [], ceiling_exceptions: [], deep_overages: [], incomplete_scopes: [] }) },
    stats: { type: Object, default: null },
    mass_tool_running: { type: Boolean, default: false },
    maps:       { type: Array,  default: () => [] },   // [{ id, name, status, district_count, flags }]
    active_map: { type: Object, default: null },        // the map currently being displayed
    setup_mode: { type: Boolean, default: false },      // set when arrived via /setup/step/3?setup=1
    // Drawing files F-ELB-008, which needs a seated election-board member
    // (R-08). Stale payloads may omit this prop entirely — absence must read
    // as "allowed", so no Boolean default (Vue would coerce missing → false).
    can_draw: { type: Boolean, default: undefined },
    // WHETHER the displayed map may be drawn into (can_draw is WHO): drafts
    // always; the ACTIVE map only during the SETUP context (the founding v1
    // map is drawn directly — no government exists yet to vote drafts
    // active). Server-computed with the same rule the F-ELB-008 handler
    // enforces; absence (stale payload) falls back to the draft-only check.
    map_drawable: { type: Boolean, default: undefined },
    constitutional: {
        // Derived thresholds from the legislature's constitutional_settings.
        // With default 5/9 settings these resolve to 9.5 / 5.0 / 4.5.
        // With operator-set 3/7 they resolve to 7.5 / 3.0 / 2.5.
        type: Object,
        default: () => ({ floor: 5, ceiling: 9, giant_threshold: 9.5, floor_boundary: 5.0, floor_override: 4.5 }),
    },
})

// Setup wizard banner — only shown when ?setup=1 on the URL.  When a map is
// active we surface the "Back to Setup →" action; otherwise we only remind the
// user what this page is for.
async function returnToSetup() {
    try {
        await fetch('/api/setup/wizard/step3/complete', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                ...csrfHeaders(),
            },
        })
    } catch (e) { /* fall through — user still gets redirected */ }
    window.location.href = '/setup'
}

// ── Constants ─────────────────────────────────────────────────────────────────
// Jurisdictions with fractional_seats >= this threshold cannot be placed in a
// district at this scope level — they must be drilled into (they would round to ≥ 10).
// Constitutional thresholds — resolved from props.constitutional with default
// 5/9 fallback (which produces 9.5 / 5.0 / 4.5 — matches the legacy
// hardcoded literals). With operator-set 3/7 settings these come out
// 7.5 / 3.0 / 2.5 and giants, floor-override flags, etc. scale accordingly.
// Plain constants rather than refs/computed: constitutional settings don't
// change mid-session (any change requires a page reload to re-fetch settings).
const GIANT_THRESHOLD = props.constitutional?.giant_threshold ?? 9.5

/**
 * THE one place this page decides whether a child is a giant (2026-08-09, the
 * Ukraine bounce). Gianthood is a cascade verdict the backend ships as
 * `is_giant` (giantChildrenForScope — the same helper the sweep and the
 * wizard read), NOT a comparison against `fractional_seats`: that float is
 * rescaled for non-giants so their shares sum to the non-giant budget, and the
 * rescaling can carry a borderline child past the threshold. Ukraine rendered
 * as a drillable 10-seat giant at 9.5244 while the server, testing the
 * unadjusted 9.4809, redirected every click back to the root.
 *
 * The threshold fallback keeps older payloads (and any partial reload that
 * predates the flag) behaving exactly as before.
 */
function isGiantChild(c) {
    if (c == null) return false
    return c.is_giant ?? ((c.fractional_seats ?? 0) >= GIANT_THRESHOLD)
}

/**
 * How many seats a child rounds to. `cascade_seats` is the budget the cascade
 * LOCKED for a giant, and is null for everyone else — so the fallback covers
 * non-giants and older payloads with identical arithmetic. This is what the
 * seats column and every giant-budget sum read, so the number on screen is the
 * engine's number rather than a re-round of a display float.
 */
function seatsOf(c) {
    return c?.cascade_seats ?? Math.round(c?.fractional_seats ?? 0)
}
const FLOOR_BOUNDARY  = props.constitutional?.floor_boundary  ?? 5.0
const FLOOR_OVERRIDE  = props.constitutional?.floor_override  ?? 4.5
const SEAT_CEILING    = props.constitutional?.ceiling         ?? 9
const SEAT_FLOOR      = props.constitutional?.floor           ?? 5

// 7-color CB-friendly palette — greedy graph coloring guarantees adjacent districts differ
const DISTRICT_COLORS = ['#E69F00', '#56B4E9', '#009E73', '#F0E442', '#0072B2', '#D55E00', '#CC79A7']
function districtFillColor(colorIndex) {
    return DISTRICT_COLORS[(colorIndex ?? 0) % 7]
}

// Mirror PHP makeShortCode() for revealed district name generation.
// Single-member districts use the MEMBER's own code (e.g. Texas → "TEX"), not the parent.
// Multi-member districts use the grandparent code (if depth-2) or parent code (depth-1) + number.
function revealedDistrictName(feat, memberCount) {
    // Mirror PHP makeShortCode():
    //   ADM1: use iso_code directly ("IND", "CHN", "USA")
    //   ADM2+ with hyphen in iso_code: use suffix ("US-CA"→"CA", "CN-HB"→"HB")
    //     (geoBoundaries stores country ISO3 at every level; hyphen = subdivision code)
    //   Fallback: strip generic geographic suffixes ("Province", "Autonomous", "Region"…)
    //     then word-initials ("Uttar Pradesh"→"UP") or first-3 ("Hubei"→"HUB")
    const GENERIC = new Set(['province', 'autonomous', 'region', 'territory', 'oblast', 'krai'])
    function codeFrom(iso, adm, name) {
        if (iso) {
            if (adm === 1) return iso.toUpperCase()  // country code: "IND", "CHN", "USA"
            const pos = iso.lastIndexOf('-')
            if (pos >= 0) {  // subdivision code: "US-CA" → "CA", "CN-HB" → "HB"
                const suffix = iso.slice(pos + 1)
                if (!/^\d+$/.test(suffix)) return suffix.toUpperCase()
            }
        }
        // Name fallback with generic-suffix stripping (fixes CHN "HP" collision)
        const allWords = (name ?? '').trim().split(/\s+/)
        const words    = allWords.filter(w => !GENERIC.has(w.toLowerCase()))
        const use      = words.length ? words : allWords
        return use.length > 1
            ? use.map(w => w[0]).join('').toUpperCase()
            : (use[0] ?? '').slice(0, 3).toUpperCase()
    }
    // Build scope prefix shared by both single- and multi-member districts:
    //   depth-1 (parent=India, grandparent=Earth→root): skip grandparent → ["IND"]
    //   depth-2 (parent=California, grandparent=USA→not root): ["USA", "CAL"]
    const prefix = []
    if (!feat.properties.grandparent_is_root &&
        (feat.properties.grandparent_iso_code || feat.properties.grandparent_name)) {
        prefix.push(codeFrom(
            feat.properties.grandparent_iso_code,
            feat.properties.grandparent_adm_level,
            feat.properties.grandparent_name,
        ))
    }
    prefix.push(codeFrom(
        feat.properties.parent_iso_code,
        feat.properties.parent_adm_level,
        feat.properties.parent_name,
    ))
    if (memberCount === 1) {
        // Single-member: prefix + member's own code → "IND CHH", "BGD RAJ"
        const memberCode = codeFrom(
            feat.properties.member_iso_code,
            feat.properties.member_adm_level,
            feat.properties.member_name,
        )
        return [...prefix, memberCode].join(' ')
    }
    // Multi-member: prefix + sequential number → "IND UP 01", "USA CAL 01"
    const num = String(feat.properties.district_number ?? 0).padStart(2, '0')
    return prefix.join(' ') + ' ' + num
}

// ── Local reactive copies ─────────────────────────────────────────────────────
// THE one districts-prop → districtsRef normalizer (setup seed, prop watcher,
// reinitMapLayers all go through it). DRAWN rows (method:'drawn' — the leaf
// giant's own scope, and composite ancestors since the descendant surfacing)
// carry no member jurisdictions and may use the leaf field names
// (label/chr/contiguous/intact/deviation), so alias them onto the composite
// row shape every sidebar template reads.
function districtRowFromProp(d) {
    const dev = d.deviation ?? d.deviation_pct
    return {
        ...d,
        id:                d.id ?? d.district_id,
        name:              d.name ?? d.label ?? '',
        // The backend's adjacency-aware index — never a list position.
        color_index:       d.color_index ?? 0,
        population:        d.population ?? 0,
        // Drawn rows may report a deviation % instead of fractional seats —
        // invert dev = (frac/seats − 1)·100 so the quality strip agrees.
        fractional_seats:  d.fractional_seats
            ?? ((d.seats > 0 && dev != null) ? d.seats * (1 + dev / 100) : 0),
        convex_hull_ratio: d.convex_hull_ratio ?? d.chr        ?? null,
        is_contiguous:     d.is_contiguous     ?? d.contiguous ?? null,
        has_integrity:     d.has_integrity     ?? d.intact     ?? null,
        members:           (d.members ?? []).map(m => ({ ...m })),   // drawn rows carry none
    }
}
const childrenRef  = ref(props.children.map(c => ({ ...c })))
const districtsRef = ref(props.districts.map(districtRowFromProp))

// Non-leaf = has constituent children, so a Type B panels map exists to link to
// (operator 2026-09-05). isRootScope is already declared later in this file.
const hasChildren = computed(() => (props.children?.length ?? 0) > 0)
// Legislature Seats = Type A + Type B combined — the whole chamber total, shown
// in the corner on BOTH maps and stable across every scope (operator 2026-09-05).
const legislatureSeats = computed(() => (props.legislature?.type_a_seats ?? 0) + (props.legislature?.type_b_seats ?? 0))

// Partial reloads (draw/split/autoseed commits, undo, drawn deletes — and the
// deferred props' first delivery after mount) hand us FRESH prop references;
// the local copies above were otherwise seeded once and went stale until a
// hard refresh. Shallow watches: Inertia's partial-reload merge keeps
// untouched keys by reference (`{ ...current, ...response }`), so these fire
// exactly when the prop was actually in a reload's only-list — and they never
// reload in turn, so no request loop is possible. They also must NOT clobber
// the optimistic local patches of the member-CRUD paths, which reload only
// ['flags','stats'] (districts keeps its reference → no trigger).
watch(() => props.districts, () => {
    districtsRef.value = props.districts.map(districtRowFromProp)
    // Selection/expansion may point at a district the reload removed.
    if (selectedDistrictId.value && !districtsRef.value.some(d => d.id === selectedDistrictId.value)) {
        selectedDistrictId.value = null
    }
    restyleAll()   // no-op until the map layers exist
})
watch(() => props.children, () => {
    childrenRef.value = props.children.map(c => ({ ...c }))
    restyleAll()
})

// ── UI state ──────────────────────────────────────────────────────────────────
const mapLoading          = ref(true)
const mapLoadBytes        = ref(0)      // bytes received so far (children + revealed combined)
const mapTotalBytes       = ref(0)      // total expected bytes (0 = unknown / indeterminate)

// 0–99 while loading (never shows 100 — overlay just disappears on completion).
// Uses accurate ratio when Content-Length is known; otherwise a soft exponential
// curve so the ring visibly fills even when nginx sends chunked gzip (no total).
// Soft curve: 1 MB ≈ 22 %, 4 MB ≈ 63 %, 8.5 MB ≈ 88 % — matches Earth-scope payload.
const mapLoadPercent = computed(() => {
    if (mapTotalBytes.value > 0) {
        return Math.min(Math.round(mapLoadBytes.value / mapTotalBytes.value * 100), 99)
    }
    if (mapLoadBytes.value > 0) {
        return Math.min(Math.round((1 - Math.exp(-mapLoadBytes.value / 4_000_000)) * 99), 99)
    }
    return 0
})
const selectedDistrictId  = ref(null)   // district highlighted on map
const editingDistrictId   = ref(null)   // 'new' | district_id | null
const pendingAdd          = ref(new Set())   // jids staged to add
const pendingRemove       = ref(new Set())   // jids staged to remove
const sidebarListEl       = ref(null)   // ref to scrollable district list container
const unassignedSectionEl = ref(null)   // ref to unassigned section root div
const isSpaceHeld         = ref(false)  // Space bar held → temporary pan mode
// Rubber-band select is always on while editing; holding Space temporarily suspends it.
const rubberBandActive    = computed(() => !!editingDistrictId.value && !isSpaceHeld.value)
const rubberBandEl        = ref(null)   // rubber-band overlay div
const savingEdit          = ref(false)
const deletingDistrictId  = ref(null)
const statusMsg           = ref(null)
let   statusTimer         = null
// Map quality panel collapse — persisted across scope navigations (same as label toggles)
const statsPanelCollapsed = ref(localStorage.getItem('leg_quality_collapsed') !== '0')
watch(statsPanelCollapsed, v => localStorage.setItem('leg_quality_collapsed', v ? '1' : '0'))

// Quality-stat color helpers: green / amber / red based on thresholds
function qualityColor(value, warnAt, badAt) {
    if (value <= warnAt) return 'text-emerald-400'
    if (value <= badAt)  return 'text-amber-400'
    return 'text-red-400'
}
function qualityColorInverse(value, goodAbove, badBelow) {
    if (value >= goodAbove) return 'text-emerald-400'
    if (value >= badBelow)  return 'text-amber-400'
    return 'text-red-400'
}

// ── Map management state ───────────────────────────────────────────────────────
const mapSelectorOpen   = ref(false)
const newMapFormOpen    = ref(false)
const newMapName        = ref('')
const creatingMap       = ref(false)   // true while POST /maps is in-flight — prevents double-submit
const renamingMapId     = ref(null)   // map currently being renamed inline
const renameValue       = ref('')
const deletingMapId     = ref(null)   // map pending delete confirmation
const copyingMapId      = ref(null)   // non-null while copy request is in-flight

// ── Wizard Stepper ────────────────────────────────────────────────────────────
// Wizard active-state, toggles, and last direction are stored in localStorage so
// they survive router.visit() remounts — same pattern as label visibility toggles.
// (wizardSteps and wizardCurrentIndex are not persisted; they are re-fetched and
//  re-derived on every mount from the current scope.)
const _wizardLs = {
    active:      `leg_wizard_${props.legislature.id}_active`,
    autoSeed:    `leg_wizard_${props.legislature.id}_autoseed`,
    skip:        `leg_wizard_${props.legislature.id}_skip`,
    lastDir:     `leg_wizard_${props.legislature.id}_lastdir`,
    newmap:      `leg_wizard_${props.legislature.id}_newmap`,
    autoStep:    `leg_wizard_${props.legislature.id}_autostep`,
    autoDelay:   `leg_wizard_${props.legislature.id}_autodelay`,
    justStepped: `leg_wizard_${props.legislature.id}_stepped`,   // gates auto-actions to step-triggered mounts
}
const wizardSteps         = ref([])     // [{ scope_id, scope_name, is_leaf }] — re-fetched on every mount
const wizardCurrentIndex  = ref(-1)    // synced to current scope after steps load
const wizardAutoSeed      = ref(localStorage.getItem(_wizardLs.autoSeed) === '1')
const wizardSkipSeeded    = ref(localStorage.getItem(_wizardLs.skip)     === '1')
const wizardAutoStep      = ref(localStorage.getItem(_wizardLs.autoStep) === '1')
const wizardAutoDelay     = ref(Math.max(1, parseInt(localStorage.getItem(_wizardLs.autoDelay) ?? '10') || 10))
const wizardAutoCountdown = ref(0)     // live countdown display (0 = timer not running)
const wizardLoading       = ref(false)
let   _wizardLastDir      = parseInt(localStorage.getItem(_wizardLs.lastDir) ?? '1') || 1
let   _autoStepTimer      = null       // interval handle for auto-step countdown

// Persist wizard toggles to localStorage whenever they change
watch(wizardAutoSeed,   v => localStorage.setItem(_wizardLs.autoSeed, v ? '1' : '0'))
watch(wizardSkipSeeded, v => localStorage.setItem(_wizardLs.skip,     v ? '1' : '0'))
watch(wizardAutoDelay,  v => {
    const clamped = Math.max(1, Math.min(120, v || 10))
    wizardAutoDelay.value = clamped
    localStorage.setItem(_wizardLs.autoDelay, String(clamped))
})
watch(wizardAutoStep, v => {
    localStorage.setItem(_wizardLs.autoStep, v ? '1' : '0')
    if (!v) { clearAutoStepTimer(); return }
    // Toggle-ON arms the countdown IMMEDIATELY (2026-07-17 — "auto step
    // doesn't work" report: the old code only ever armed on a stepper-arrow
    // mount, so checking the box mid-scope did nothing until the operator
    // happened to click →). Safe now: the tick HOLDS while any seed/commit
    // is in flight, so an early-armed timer can never advance mid-operation.
    startAutoStepTimer()
})

// Set of parent jurisdiction IDs whose sub-districts are shown on the map
// (the parent polygon is hidden; the sub-district polygons are shown instead)
const brokenGiantIds  = ref(new Set())

// ── Phase H — manual district drawing for a childless leaf giant ────────────
// The current scope is a line-split scope when it has no child jurisdictions
// to compose from AND it needs more seats than one district can hold:
//  - a non-root childless scope (the classic leaf giant — the giant-guard
//    only lets giants reach a non-root scope), or
//  - the ROOT itself when this is a childless legislature whose lawful size
//    exceeds the ceiling (cycle-2 leaf law, 2026-07-19: an over-ceiling leaf
//    legislature line-splits its own districts — mirrors
//    LeafGiantResolver::context()'s root-leaf branch).
const isLeafGiantScope = computed(() =>
    !!props.scope?.id
    && (props.children?.length ?? 0) === 0
    && (
        props.scope.id !== props.legislature?.root_jurisdiction_id
        || (props.legislature?.type_a_seats ?? 0) > SEAT_CEILING
    )
)
// Drawing writes into a DRAFT plan — or the ACTIVE founding (v1) map while
// the jurisdiction is in the SETUP context (server-computed map_drawable
// carries that rule; the name predates it — read "draw target is editable").
const drawTargetIsDraft = computed(() =>
    props.map_drawable !== undefined
        ? props.map_drawable === true
        : (props.active_map?.status ?? null) === 'draft'
)
// Server-side authorship gate for the mutating draw endpoints — only an
// explicit false locks the tools (undefined = stale payload = allowed).
const canDraw = computed(() => props.can_draw !== false)
// Phase 5e — drawn-district rows at a leaf-giant scope. The districts prop
// carries the DRAWN districts here (there are no children to compose); every
// field falls back so older member-shaped payloads render without crashing.
const leafDrawnDistricts = computed(() => {
    if (!isLeafGiantScope.value) return []
    return districtsRef.value.map((d, i) => ({
        id:         d.district_id ?? d.id,
        label:      d.label ?? d.name ?? '',
        seats:      d.seats ?? 0,
        population: d.population ?? 0,
        deviation:  d.deviation ?? d.deviation_pct
            ?? ((d.seats > 0 && (d.fractional_seats ?? 0) > 0)
                ? (d.fractional_seats / d.seats - 1) * 100 : null),
        chr:        d.chr ?? d.convex_hull_ratio ?? null,
        contiguous: d.contiguous ?? d.is_contiguous ?? null,
        intact:     d.intact ?? d.has_integrity ?? null,
        // Match the map layer: revealed features color by the backend's
        // adjacency-aware color_index (districtRowFromProp guarantees it);
        // list position remains only as a last-resort fallback.
        colorIndex: d.color_index ?? i,
    }))
})
const showLeafDrawnList = computed(() =>
    isLeafGiantScope.value && leafDrawnDistricts.value.length > 0
)
// Leaf counters: Assigned = committed drawn seats. Unassigned reuses
// remainingBudget (scope_seats − committed, clamped ≥ 0 — a childless leaf
// has no giant children, so the giant term is always 0).
const leafDrawnSeats = computed(() =>
    districtsRef.value.reduce((s, d) => s + (d.seats ?? 0), 0)
)
// Seat-budget arithmetic must not count DRAWN rows at COMPOSITE scopes: those
// districts live inside descendant leaf giants, whose whole budget is already
// in the giant term (child_assigned_seats / Math.round(fractional_seats)) —
// counting them again would double-book the giant's seats. At the leaf scope
// itself the drawn rows ARE the committed seats, so all rows count there.
const seatCountableDistricts = computed(() =>
    isLeafGiantScope.value
        ? districtsRef.value
        : districtsRef.value.filter(d => d.method !== 'drawn')
)
// Demo-mode helper strip: seats the signed-in user on the election board so
// can_draw flips without running an election. WORLD-keyed (the server-shared
// devBar flag), never build-keyed — import.meta.env.DEV leaked the affordance
// into dev builds of production worlds (the nav.js registry warning).
const page = usePage()
const devSeatVisible = computed(() =>
    page.props.devBar === true
    && props.can_draw === false
    && !!page.props.auth?.user
)
const devSeatBusy = ref(false)
const devSeatMsg  = ref('')
async function devSeatMe() {
    if (devSeatBusy.value) return
    devSeatBusy.value = true
    devSeatMsg.value  = ''
    try {
        const resp = await fetch('/dev/board/seat', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ legislature_id: props.legislature.id }),
        })
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            // Prod builds don't register the route at all — say so plainly.
            devSeatMsg.value = resp.status === 404
                ? (err.message ?? err.error ?? t('c_legislature_pages.districts.err_dev_route', 'Dev seat route not available in this build (404).'))
                : apiError(resp, err, t('c_legislature_pages.districts.err_dev_seat', 'Dev seat failed.'))
            return
        }
        router.reload()   // can_draw is recomputed server-side now that R-08 is seated
    } catch (e) {
        devSeatMsg.value = t('c_legislature_pages.districts.err_dev_seat_net', 'Dev seat failed — network error.')
    } finally {
        devSeatBusy.value = false
    }
}
const drawMode   = ref(false)
const drawMethod = ref('split')  // 'split' (line bisection) | 'polygon' (freeform)
const drawProbe  = ref(null)     // polygon mode: { population, implied_seats, in_band, contiguous, within_giant }
const splitSides = ref(null)     // split mode: { sides:[{population,implied_seats,in_band}], both_in_band, total }
const drawBusy   = ref(false)
const drawError  = ref('')
let _drawControl = null
let _drawnItems  = null
let _drawnLayer  = null
let _probeSeq    = 0
// Phase 5e — polygon vertex snapping. Rings are collected per reinit (the
// giant's own outline + every live drawn-district ring) and tested in SCREEN
// pixels so the feel is zoom-independent. Alt held at the cursor disables
// snapping for that click.
const SNAP_PX    = 12
let _snapRings   = []     // [[L.LatLng, …], …] — leaf scope only, else empty
let _snapMarker  = null   // amber dot shown while the cursor is in snap range
let _snapAltHeld = false
// Split-line interaction (two taps place the cut; panning stays enabled — a
// drag is always a pan, only a tap places a point).
let _splitPts      = []          // [L.latLng, L.latLng] once a cut is set
const splitArmed   = ref(false)  // first point placed, awaiting the second tap
let _splitLine     = null        // L.polyline blade
let _splitMarkers  = []          // armed dot, or the 2 endpoint + 1 mid drag handles
const snapBusy     = ref(false)  // split-balance POST in-flight

// Undo-last — one LIFO entry per successful commit this page-session; each undo
// DELETEs the districts that commit created (newest first).
const undoStack = ref([])        // [{ label, ids: [district_id, …] }]
const undoBusy  = ref(false)

// Mobile draw bar — mirrors the portrait-stack breakpoint of .lm-split below.
const _drawBarMq = typeof window.matchMedia === 'function'
    ? window.matchMedia('(orientation: portrait) and (max-width: 768px)')
    : null
const isPortraitPhone = ref(_drawBarMq?.matches ?? false)
function _onDrawBarMq(e) { isPortraitPhone.value = e.matches }
_drawBarMq?.addEventListener('change', _onDrawBarMq)
const showMobileDrawBar = computed(() => drawMode.value && isPortraitPhone.value)

// Autoseed-lines (Phase 5b) — a whole-plan preview from the splitline autoseeder,
// rendered as a translucent proposal overlay until accepted (commit by plan_hash)
// or discarded. Propose AND Accept are gated on drawTargetIsDraft: the panel
// never mints a draft, so proposing against a non-draft plan is a dead end.
const autoseedPlan       = ref(null)   // { plan_hash, template, seat_sizes, quota, total_pop, cuts, seeds?, districts }
const autoseedBusy       = ref(false)  // preview POST in-flight
const autoseedCommitBusy = ref(false)  // commit POST in-flight
const autoseedError      = ref('')
let _autoseedLayers      = null        // L.FeatureGroup — proposal fills + dashed cut lines + seed dots

// Autoseed template picker — the SAME line-split tools the auto run's leaf
// ladder tries, in the SAME order (operator order 2026-09-05; the ladder is
// LeafGiantResolver::orderTemplates): shortest, box, community cells,
// vertical strips, horizontal strips, components. The choice persists across
// sessions like the label toggles. The COMMIT always sends the template
// stored on the previewed plan, never the picker's live value (the picker may
// move while a proposal is still open).
const AUTOSEED_TEMPLATES = [
    { key: 'shortest',          label: t('c_legislature_pages.districts.tpl_shortest', 'Shortest lines'),    hint: t('c_legislature_pages.districts.tpl_shortest_hint', 'neutral, compact') },
    { key: 'box',               label: t('c_legislature_pages.districts.tpl_box', 'Box'),               hint: t('c_legislature_pages.districts.tpl_box_hint', 'envelope cuts, fast') },
    { key: 'community_cells',   label: t('c_legislature_pages.districts.tpl_community_cells', 'Community cells'),   hint: t('c_legislature_pages.districts.tpl_community_cells_hint', 'keeps towns whole') },
    { key: 'vertical_strips',   label: t('c_legislature_pages.districts.tpl_vertical_strips', 'Vertical strips') },
    { key: 'horizontal_strips', label: t('c_legislature_pages.districts.tpl_horizontal_strips', 'Horizontal strips') },
    { key: 'components',        label: t('c_legislature_pages.districts.tpl_components', 'Components'),        hint: t('c_legislature_pages.districts.tpl_components_hint', 'whole landmasses, no cut') },
]
const _autoseedTplStored = localStorage.getItem('leg_autoseed_template')
// The picker STARTS at the constitutional default (Setup Option
// districting_autoseed_template, via props.constitutional); a per-run
// override the operator made earlier (localStorage) still wins.
const _autoseedTplDefault = props.constitutional?.autoseed_template ?? 'shortest'
const autoseedTemplate = ref(
    AUTOSEED_TEMPLATES.some(t => t.key === _autoseedTplStored)
        ? _autoseedTplStored
        : (AUTOSEED_TEMPLATES.some(t => t.key === _autoseedTplDefault) ? _autoseedTplDefault : 'shortest')
)
watch(autoseedTemplate, v => localStorage.setItem('leg_autoseed_template', v))
function autoseedTemplateLabel(key) {
    return AUTOSEED_TEMPLATES.find(tpl => tpl.key === key)?.label ?? (key || t('c_legislature_pages.districts.tpl_shortest', 'Shortest lines'))
}

// Unified leaf toolbar (2026-07-17 UX rework, operator direction): ONE method
// selector drives everything — the four autoseed templates PLUS '✏️ Manual
// draw'. Picking a template arms the ⚡ Autoseed button (which IS the propose
// button — same slot as the composite scopes' ⚡, beside ✕ Clear, stepper
// beneath); picking Manual draw reveals the draw tools. There is no standalone
// Draw button any more.
const leafTool = ref(autoseedTemplate.value)
watch(leafTool, (v, prev) => {
    if (v === 'manual') {
        if (!canDraw.value || !drawTargetIsDraft.value) {
            showStatus('error', !canDraw.value
                ? t('c_legislature_pages.districts.toast_draw_locked', 'Drawing files F-ELB-008 — requires a seated election-board member (R-08).')
                : t('c_legislature_pages.districts.toast_edits_draft', 'Drawing edits a draft plan — pick or create one with the [+] beside the MAP selector.'))
            leafTool.value = prev !== 'manual' ? prev : autoseedTemplate.value
            return
        }
        discardAutoseedPlan()          // an open proposal and draw mode never coexist
        if (!drawMode.value) enterDrawMode()
    } else {
        autoseedTemplate.value = v     // write through — sweep + preview follow the picker
        if (drawMode.value) exitDrawMode()
    }
})

// Mixed autoseed: label a wizard step by its creation method — ✂ marks a
// childless leaf giant the autoseeder LINE-SPLITS (backend is_leaf flag);
// unmarked steps are composite (grouped from child units).
function wizardStepLabel(step) {
    if (!step) return null
    return (step.is_leaf ? '✂ ' : '') + (step.scope_name ?? '—')
}

const massToolPanel   = ref(null)   // null | 'reseed' | 'clear'
const massToolScope   = ref(null)   // selected operation_scope key
const massToolRunning = ref(false)
// ── Background mass job tracking ───────────────────────────────────────────
// Set to true if a mass operation is in flight (persists across navigation via cache flag).
const massJobRunning    = ref(props.mass_tool_running ?? false)
const massProgress      = ref(null)   // { current_scope, completed, total, phase, phase_label, phase_current, phase_total, scope_started_at, ... }
const massScopeElapsed  = ref('')
const haltRequesting    = ref(false)
let   massStatusTimer   = null
let   elapsedTimer      = null

async function haltMassOperation() {
    if (haltRequesting.value) return
    haltRequesting.value = true
    // Halting means "stop the machine" — that includes the wizard's own march.
    wizardAutoStep.value = false
    wizardAutoSeed.value = false
    clearAutoStepTimer()
    try {
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/mass-halt`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                ...csrfHeaders(),
            },
        })
        const data = await resp.json().catch(() => ({}))
        if (data.cleared) {
            // Ghost state: the queued job never started, the server cleared
            // the flags outright — unblock the UI immediately.
            massJobRunning.value = false
            showStatus('success', t('c_legislature_pages.districts.toast_halted_cleared', 'Halted — the stuck operation was cleared. You can autoseed again.'))
        }
    } catch (e) {
        // Non-fatal — operator can retry. The Halt is a cache flag; if the
        // POST hits the server, the job will see it on the next scope boundary.
        console.warn('mass-halt POST failed (will retry on next click):', e)
    } finally {
        // Keep the button locked briefly so a double-click doesn't spam the
        // server; the polling loop will pick up the new "halting" phase.
        setTimeout(() => { haltRequesting.value = false }, 1500)
    }
}

function updateElapsed() {
    if (massProgress.value?.scope_started_at) {
        const secs = Math.floor(Date.now() / 1000 - massProgress.value.scope_started_at)
        const m = Math.floor(secs / 60), s = secs % 60
        massScopeElapsed.value = m > 0 ? `${m}m ${s}s` : `${s}s`
    } else {
        massScopeElapsed.value = ''
    }
}

function startMassStatusPolling() {
    // Re-entry guard: if either timer is already running, the caller is asking
    // for a poll that's already in progress — keep the existing one rather
    // than tearing it down and starting fresh (a fresh start would re-trigger
    // an immediate fetch and reset the cadence).
    if (massStatusTimer || elapsedTimer) return
    elapsedTimer = setInterval(updateElapsed, 1000)
    massStatusTimer = setInterval(async () => {
        try {
            // Per-poll timeout — a hung fetch piles up silently; fail the tick
            // and let the next interval retry instead.
            const res  = await fetch(`/api/legislatures/${props.legislature.id}/mass-status`,
                { signal: AbortSignal.timeout(15_000) })
            const data = await res.json()
            if (data.mass_progress) {
                massProgress.value = data.mass_progress
            }
            if (!data.running) {
                massJobRunning.value  = false
                massProgress.value    = null
                clearInterval(massStatusTimer)
                clearInterval(elapsedTimer)
                massStatusTimer = null
                elapsedTimer    = null
                // Reload the page to get fresh district data
                router.visit(mapUrl(props.scope.id))
            }
        } catch (_) { /* network hiccup — keep polling */ }
    }, 2500)
}

// Mixed autoseed (2026-07-17): the recursive sweeps now also LINE-DRAW every
// childless giant they reach (an area with more seats than the ceiling but no
// smaller units to group) — one operation produces the complete map, composite
// + line-split districts together. "All — recursively" from the root is the
// canonical produce-the-whole-map run.
const MASS_SCOPES = [
    { key: 'map_view_unassigned',          label: t('c_legislature_pages.districts.scope_unassigned_label', 'Unassigned — this scope'),  desc: t('c_legislature_pages.districts.scope_unassigned_desc', 'Fill gaps only, keep existing districts'),            clearable: false },
    { key: 'map_view_all',                 label: t('c_legislature_pages.districts.scope_all_label', 'All — this scope'),         desc: t('c_legislature_pages.districts.scope_all_desc', 'Clear and redo all districts at this level'),         clearable: true,  clearDesc: t('c_legislature_pages.districts.scope_all_cleardesc', 'Remove all districts at this level') },
    { key: 'map_plus_children_unassigned', label: t('c_legislature_pages.districts.scope_unassigned_rec_label', 'Unassigned — recursively'), desc: t('c_legislature_pages.districts.scope_unassigned_rec_desc', 'Fill gaps here and at every nested giant scope — undivided giants are line-drawn automatically'), clearable: false },
    { key: 'map_plus_children_all',        label: t('c_legislature_pages.districts.scope_all_rec_label', 'All — recursively'),        desc: t('c_legislature_pages.districts.scope_all_rec_desc', 'Clear and redo here and at every nested giant scope, line-drawing undivided giants — the complete map in one run'), clearable: true,  clearDesc: t('c_legislature_pages.districts.scope_all_rec_cleardesc', 'Remove all districts here and at every nested giant scope') },
]

// Clear only removes existing districts, so the "Unassigned" (fill-gaps) scopes
// are meaningless for it — show only the "All" scopes, with Clear-appropriate
// wording. Reseed shows all four with fill-gap wording.
const visibleMassScopes = computed(() => {
    const isClear = massToolPanel.value === 'clear'
    return MASS_SCOPES
        .filter(o => !isClear || o.clearable)
        .map(o => ({ ...o, desc: isClear ? (o.clearDesc ?? o.desc) : o.desc }))
})

// Label layer visibility toggles
// Label toggles — persisted in localStorage so they survive Inertia scope navigations
// (router.visit() re-mounts the component; ref(false) would reset on every drill-down).
const LS = {
    seats:  'leg_label_seats',
    pop:    'leg_label_pop',
    names:  'leg_label_names',
    jurs:   'leg_label_jurs',
    stats:  'leg_label_stats',
    raster: 'leg_overlay_raster',   // WorldPop heatmap visible? Off by default — opt-in.
}
const showSeatsLabels        = ref(localStorage.getItem(LS.seats) === '1')
const showMembersLabels      = ref(localStorage.getItem(LS.pop)   === '1')
const showNameLabels         = ref(localStorage.getItem(LS.names) === '1')
const showStatsLabels        = ref(localStorage.getItem(LS.stats) === '1')
// WorldPop raster overlay — mirrors the Jurisdictions/Show.vue pattern.
// Uses a separate localStorage key from the jurisdiction page so the two
// views can be toggled independently.
const showRaster             = ref(localStorage.getItem(LS.raster) === '1')
const rasterLoading          = ref(false)   // shown in the small banner while tiles fetch

// Single combined district label group — one badge per district, rebuilt on every toggle change.
// Pre-computed label data cached here so rebuilds are fast (no GeoJSON re-iteration).
let districtLabelGroup = null
let _districtLabelData = []   // [{ distId, center, name, seats, popStr, fracStr, color }]

// ── Quality-tier color helpers (used in both map labels and sidebar strip) ────
// These mirror the thresholds in computeConstitutionalStats() and the sidebar CSS.
function devColor(dev) {   // population deviation %
    if (dev == null) return '#9ca3af'
    return Math.abs(dev) <= 5 ? '#34d399' : Math.abs(dev) <= 10 ? '#fbbf24' : '#f87171'
}
function chrColor(chr) {   // convex hull ratio
    if (chr == null) return '#9ca3af'
    return chr >= 0.70 ? '#34d399' : chr >= 0.50 ? '#fbbf24' : '#f87171'
}
function contigColor(isContiguous) {
    if (isContiguous === true)  return '#34d399'
    if (isContiguous === false) return '#f87171'
    return '#9ca3af'
}
// Label text mirrors Map Quality section headings so users can correlate at a glance:
//   devLabel       → "Population Equality" section  (e.g. "Dev +1.5%")
//   shapeLabel     → "Shape Compactness" section    (e.g. "CHR 0.742 (Moderate)")
//   contigLabel    → "Contiguity" section            (e.g. "✓ Contig" / "✗ Non-contig")
//   integrityLabel → "Community Integrity" section  (e.g. "✓ Intact" / "✗ Needs tools")
function devLabel(dev) {
    if (dev == null) return t('c_legislature_pages.districts.dev_unknown', 'Dev ?')
    const sign = dev >= 0 ? '+' : ''
    return t('c_legislature_pages.districts.dev_value', { value: `${sign}${percentText(dev, 1)}` })
}
function shapeLabel(chr) {
    if (chr == null) return t('c_legislature_pages.districts.chr_dash', 'CHR —')
    const tier = chr >= 0.70 ? t('c_legislature_pages.districts.tier_compact', 'Compact') : chr >= 0.50 ? t('c_legislature_pages.districts.tier_moderate', 'Moderate') : t('c_legislature_pages.districts.tier_irregular', 'Irregular')
    return t('c_legislature_pages.districts.shape_value', { chr: fixedText(chr, 3), tier })
}
function integrityColor(hasIntegrity) {
    if (hasIntegrity === true)  return '#34d399'
    if (hasIntegrity === false) return '#f87171'
    return '#9ca3af'
}
function integrityLabel(hasIntegrity) {
    if (hasIntegrity === true)  return t('c_legislature_pages.districts.integrity_intact', '✓ Intact')
    if (hasIntegrity === false) return t('c_legislature_pages.districts.integrity_needs_tools', '✗ Needs tools')
    return t('c_legislature_pages.districts.integrity_unknown', '? Integrity')
}
function chrLabel(chr) {   // short form for map badges where space is tight
    if (chr == null) return '—'
    return fixedText(chr, 3)
}
function contigLabel(isContiguous) {
    if (isContiguous === true)  return t('c_legislature_pages.districts.contig_yes', '✓ Contig')
    if (isContiguous === false) return t('c_legislature_pages.districts.contig_no', '✗ Non-contig')
    return t('c_legislature_pages.districts.contig_unknown', '? Contig')
}

function rebuildDistrictLabelGroup() {
    if (!districtLabelGroup) return
    districtLabelGroup.clearLayers()
    const anyActive = showSeatsLabels.value || showMembersLabels.value || showNameLabels.value || showStatsLabels.value
    if (!anyActive) { districtLabelGroup.remove(); return }
    for (const item of _districtLabelData) {
        const lines = []
        if (showNameLabels.value && item.name)
            lines.push(item.name)
        if (showSeatsLabels.value && item.seats != null)
            lines.push(`<span class="district-label-stat">${t('c_legislature_pages.districts.map_seats', { n: item.seats })}</span>`)
        if (showMembersLabels.value)
            lines.push(`<span class="district-label-stat">${t('c_legislature_pages.districts.map_pop_rep', { pop: item.popStr, rep: item.fracStr })}</span>`)
        if (showStatsLabels.value) {
            // Four color-coded quality indicators across two lines
            const dCol  = devColor(item.dev)
            const cCol  = chrColor(item.chr)
            const kCol  = contigColor(item.isContiguous)
            const iCol  = integrityColor(item.hasIntegrity)
            lines.push(
                `<span class="district-label-stat">` +
                `<span style="color:${dCol}">${devLabel(item.dev)}</span>` +
                ` · <span style="color:${cCol}">${t('c_legislature_pages.districts.col_chr', 'CHR')} ${chrLabel(item.chr)}</span>` +
                `</span>`
            )
            lines.push(
                `<span class="district-label-stat">` +
                `<span style="color:${kCol}">${contigLabel(item.isContiguous)}</span>` +
                ` · <span style="color:${iCol}">${integrityLabel(item.hasIntegrity)}</span>` +
                `</span>`
            )
        }
        if (!lines.length) continue
        const dIcon = L.divIcon({
            className: '',
            html: `<div class="district-label-name" data-district-id="${item.distId}" style="border-color:${item.color}">${lines.join('')}</div>`,
            iconSize: null, iconAnchor: [0, 0],
        })
        addLabelWraps(districtLabelGroup, item.center, dIcon)
    }
    districtLabelGroup.addTo(_map)
}

function toggleSeatsLabels() {
    showSeatsLabels.value = !showSeatsLabels.value
    localStorage.setItem(LS.seats, showSeatsLabels.value ? '1' : '0')
    rebuildDistrictLabelGroup()
}
function toggleMembersLabels() {
    showMembersLabels.value = !showMembersLabels.value
    localStorage.setItem(LS.pop, showMembersLabels.value ? '1' : '0')
    rebuildDistrictLabelGroup()
}
function toggleNameLabels() {
    showNameLabels.value = !showNameLabels.value
    localStorage.setItem(LS.names, showNameLabels.value ? '1' : '0')
    rebuildDistrictLabelGroup()
}
function toggleStatsLabels() {
    showStatsLabels.value = !showStatsLabels.value
    localStorage.setItem(LS.stats, showStatsLabels.value ? '1' : '0')
    rebuildDistrictLabelGroup()
}

// Jurisdiction name label layer — subdued text labels for each child jurisdiction polygon
const showJurisdictionLabels = ref(labelOn(localStorage.getItem(LS.jurs), !hasEditors.value))
let   jurisdictionLabelGroup = null

function toggleJurisdictionLabels() {
    showJurisdictionLabels.value = !showJurisdictionLabels.value
    localStorage.setItem(LS.jurs, showJurisdictionLabels.value ? '1' : '0')
    if (!jurisdictionLabelGroup) return
    if (showJurisdictionLabels.value) jurisdictionLabelGroup.addTo(_map)
    else                              jurisdictionLabelGroup.remove()
}

// ── Jurisdiction label HTML builder ──────────────────────────────────────────
// Generates the divIcon HTML for a single child jurisdiction, including:
//   • Font weight proportional to fractional_seats (gravity indicator)
//   • In draw mode: delta indicator (+/−X.XX ▲/▼) and adjacency-based opacity
function buildJursLabelHtml(child) {
    const frac        = child.fractional_seats
    const isEditing   = !!editingDistrictId.value
    const isInPending = pendingAdd.value.has(child.id)

    // Font weight scales with fractional seats — heavier = more decision "gravity"
    const fw = frac >= 8 ? 800 : frac >= 6 ? 700 : frac >= 4 ? 500 : 400

    // ── Draw-mode delta indicator ─────────────────────────────────────────────
    let deltaHtml = ''
    if (isEditing && !isGiantChild(child)) {
        const baseFrac  = pendingFractionalTotal.value
        const afterFrac = isInPending ? baseFrac - frac : baseFrac + frac

        // Use raw fractional distance — integer rounding masks progress when the
        // pending total is close to (but not yet at) an integer target like 5.0.
        const curDist  = distFromSuboptimalTarget(baseFrac)
        const nextDist = distFromSuboptimalTarget(afterFrac)
        const closer   = nextDist < curDist
        const further  = nextDist > curDist

        const sigStr = isInPending ? '−' : '+'
        const numStr = fixedText(frac, 2)
        const arrow  = closer ? '▲' : further ? '▼' : '↔'
        const color  = closer ? '#4ade80' : further ? '#f87171' : '#94a3b8'

        deltaHtml = `<span style="color:${color};font-size:9px;display:block;line-height:1.3;letter-spacing:0">${sigStr}${numStr} ${arrow}</span>`
    }

    // ── Adjacency-based opacity ───────────────────────────────────────────────
    // Only dim non-adjacent labels once the fractional total reaches the target —
    // while still accumulating toward the target the whole map should stay visible
    // so the user can keep chain-selecting toward it without a "grey wall" forming.
    let opacity = 1.0
    if (isEditing && pendingAdd.value.size > 0 && !isInPending) {
        const cfg           = suboptimalConfig.value
        // d === 0 means floor-exception scope — no meaningful compositable target,
        // so never dim (the user should select all available jurisdictions freely).
        const atOrPastTarget = cfg && cfg.d > 0 && pendingFractionalTotal.value >= cfg.q
        if (atOrPastTarget) {
            const adj             = _adjacencyMap?.[child.id]
            const bordersSelection = adj && [...pendingAdd.value].some(pid => adj.has(pid))
            if (!bordersSelection) opacity = 0.45
        }
    }

    // A map to read has the name alone, so more names have room. The figures are in the list.
    if (!hasEditors.value) return `<div class="jurisdiction-name-label" data-size="${Number(child.population) || 0}" style="font-weight:${fw}">${child.name}</div>`
    return `<div class="jurisdiction-name-label" data-size="${Number(child.population) || 0}" style="font-weight:${fw};opacity:${opacity}">`
         + `${child.name}<br>`
         + `<span class="jurisdiction-pop-label">${formatPop(child.population)}</span>`
         + `<span class="jurisdiction-rep-label"> · ${fixedText(frac, 2)}</span>`
         + deltaHtml
         + `</div>`
}

// ── Adjacency map builder ─────────────────────────────────────────────────────
// O(n²) bounding-box proximity check. Called once after map layers load.
// EPS = 0.01° (~1 km) tolerates border gaps in simplified GeoJSON.
function buildAdjacencyMap() {
    _adjacencyMap = {}
    const children = childrenRef.value
    for (const c of children) _adjacencyMap[c.id] = new Set()
    const EPS = 0.01
    for (let i = 0; i < children.length; i++) {
        const li = nativeLayer(children[i].id)
        if (!li) continue
        let bi; try { bi = li.getBounds() } catch { continue }
        for (let j = i + 1; j < children.length; j++) {
            const lj = nativeLayer(children[j].id)
            if (!lj) continue
            let bj; try { bj = lj.getBounds() } catch { continue }
            if (bi.getWest()  <= bj.getEast()  + EPS &&
                bi.getEast()  >= bj.getWest()  - EPS &&
                bi.getSouth() <= bj.getNorth() + EPS &&
                bi.getNorth() >= bj.getSouth() - EPS) {
                _adjacencyMap[children[i].id].add(children[j].id)
                _adjacencyMap[children[j].id].add(children[i].id)
            }
        }
    }
}

// ── Jurs label refresh (draw-mode reactive update) ────────────────────────────
// Calls setIcon() on each stored marker so label content/style updates in-place
// without rebuilding or repositioning the layer.
function refreshJursLabels() {
    if (!jurisdictionLabelGroup) return
    for (const child of childrenRef.value) {
        const markers = jursLabelMarkers[child.id]
        if (!markers) continue
        const icon = L.divIcon({
            className:  '',
            html:       buildJursLabelHtml(child),
            iconSize:   null,
            iconAnchor: [0, 0],
        })
        // jursLabelMarkers[child.id] is the [native, −360, +360] wrap set.
        for (const m of markers) m.setIcon(icon)
    }
}

// Reference to the Leaflet map instance (set in onMounted)
let _map = null
// One canvas for every place and district shape (W-0670): one element for all shapes instead
// of one SVG element per shape. Hover, click and style calls per shape work as before.
let _shapeCanvas = null
// district_id → the drawn shapes of that district on the map. The read-only list
// uses it to move the map to a district that has no member places.
let _readOnlyDistrictLayers = new Map()
let _reinitRevision = 0   // incremented on every reinitMapLayers() call; guards against stale fetches

// Floor zoom so the world fills the container vertically (256·2^z = h → z = log2(h/256)).
// Extracted so the resize observer can recompute it after the container height changes
// (device rotation, portrait re-stack). Mirrors the inline calc the map init used.
const computeMinZoom = floorZoom

// ── Antimeridian wrap helpers ──────────────────────────────────────────────
// Leaflet wraps TileLayers automatically across ±180° longitude, but vector
// GeoJSON layers render once at their native coordinates. For Pacific-centred
// or Americas-centred viewing, this leaves empty patches where Russia / NZ /
// Fiji should appear on the wraparound. We address that by cloning each
// polygon layer at -360° and +360° longitude as non-interactive companions.
// Three copies (centre + two wraps) covers any standard-screen viewport
// (~1.5× world width max). Mirrors the pattern in Jurisdictions/Show.vue.
function shiftCoords(coords, delta) {
    if (typeof coords[0] === 'number') return [coords[0] + delta, coords[1]]
    return coords.map(c => shiftCoords(c, delta))
}
function shiftedGeojson(geojson, delta) {
    if (!geojson || !geojson.features) return null
    return {
        type:     'FeatureCollection',
        features: geojson.features.map(f => ({
            ...f,
            geometry: f.geometry ? {
                ...f.geometry,
                coordinates: shiftCoords(f.geometry.coordinates, delta),
            } : null,
        })),
    }
}
function addAntimeridianWraps(geojson, styleFn, onEachFeature = null) {
    // When onEachFeature is supplied the wrap clones become INTERACTIVE with
    // the same handlers as the native polygon — so hovering or clicking
    // Russia's Chukotka (or Fiji / NZ) on the OPPOSITE side of the map via a
    // wrap clone behaves identically to the native copy. Cross-copy
    // highlighting works because the child handler restyles every entry in
    // layerByJid[jid] and the revealed handler restyles every member in its
    // districtLayerMap — clones register into those same structures. Without
    // an onEachFeature the clones stay non-interactive (used for the
    // parent-outline layer, which is decorative only).
    if (!_map) return
    for (const dx of [-360, 360]) {
        const shifted = shiftedGeojson(geojson, dx)
        if (shifted && shifted.features.length > 0) {
            L.geoJSON(shifted, {
                style:        styleFn,
                interactive:  onEachFeature !== null,
                keyboard:     false,
                onEachFeature: onEachFeature ?? undefined,
                renderer:     _shapeCanvas ?? undefined,
            }).addTo(_map)
        }
    }
}

// Label counterpart to addAntimeridianWraps(): a Leaflet marker at lng L renders
// on exactly ONE world copy, so a label placed at a feature's native centre never
// appears on that feature's ±360° wrap clones (the Brazil-past-the-dateline copy
// shows polygons but no labels). Add the same marker at lng, lng−360 and lng+360
// so the label rides along with whichever polygon copy is in view. The off-screen
// clones are just detached DOM until the operator pans across the dateline, exactly
// like the polygon wrap clones. Returns the markers created (native first) so
// callers that update content later (refreshJursLabels) can setIcon() every copy.
function addLabelWraps(group, center, icon) {
    const markers = []
    for (const dx of [0, -360, 360]) {
        const m = L.marker(L.latLng(center.lat, center.lng + dx), { icon, interactive: false })
        group.addLayer(m)
        markers.push(m)
    }
    return markers
}

// WorldPop raster TileLayer — created lazily on first toggle-on so we don't
// pay the network cost when the operator never enables the overlay. Pattern
// mirrors Jurisdictions/Show.vue's applyRasterOverlay().
let rasterLayer = null

function applyRasterOverlay() {
    if (!_map) return
    if (showRaster.value) {
        if (!rasterLayer) {
            rasterLayer = L.tileLayer('/api/rasters/{z}/{x}/{y}.png', {
                minZoom: 0,
                // maxNativeZoom, NOT maxZoom: z12 is the deepest tile the backend
                // generates (RasterTileController::MAX_ZOOM ≈ WorldPop's ~100 m
                // native resolution) — past z12 Leaflet keeps the z12 tiles and
                // CSS-upscales them. A layer-level `maxZoom` would make Leaflet
                // clamp the whole MAP to 12 while the overlay is on (map zoom
                // limits derive from its layers), forcibly yanking out an operator
                // who zoomed in to draw a line. Honest blockiness beats a cap.
                maxNativeZoom: 12,
                opacity: 0.7,
                tms: false,
                attribution: `${t('c_jurisdictions.show.attr_population', 'Population')} &copy; <a href="https://www.worldpop.org/" target="_blank" rel="noopener">WorldPop</a>`,
                // Same flicker-prevention flags as the Jurisdictions page:
                // don't keep stretched parent-zoom tiles while new tiles
                // load — a semi-transparent overlay stacks visually when
                // old + new coexist mid-zoom.
                keepBuffer:        0,
                updateWhenZooming: false,
                updateWhenIdle:    true,
            })
            rasterLayer.on('loading', () => { rasterLoading.value = true })
            rasterLayer.on('load',    () => { rasterLoading.value = false })
        }
        if (!_map.hasLayer(rasterLayer)) {
            rasterLayer.addTo(_map)
            // Default tilePane (z=200) sits above basemapPane (z=150) and
            // below overlayPane (z=400). The district polygons stay on top.
        }
    } else if (rasterLayer && _map.hasLayer(rasterLayer)) {
        _map.removeLayer(rasterLayer)
        rasterLoading.value = false
    }
}

// Persist toggle to localStorage AND apply the overlay change to the map.
watch(showRaster, v => {
    localStorage.setItem(LS.raster, v ? '1' : '0')
    applyRasterOverlay()
})

function toggleRaster() {
    showRaster.value = !showRaster.value
}

// Rubber-band drag state — module-level so cancelEdit() can reset it
let _dragStart    = null   // container point where the drag began; null = no drag in progress
let _dragIsRemove = false  // true = Ctrl was held at mousedown → remove gesture

// Jurs label marker registry — populated during jurisdictionLabelGroup build;
// cleared on scope change; used by refreshJursLabels() to call setIcon() in-place.
const jursLabelMarkers = {}  // jid → L.Marker[]  ([native, −360, +360] antimeridian wrap copies)

// Bounding-box adjacency map — jid → Set<jid>; built once after layers load.
let _adjacencyMap = null

// Timestamp of the last cancelEdit() call — used to suppress the auto-start-on-click
// behaviour for a brief window after cancel so that clicking ✕ can't accidentally
// re-enter draw mode within the same (or a near-simultaneous) event sequence.
let _lastCancelTime = 0
const CANCEL_DEBOUNCE_MS = 300

// Map layer registry  { jid: leafletLayer }
const layerByJid = {}

// ── Computed ──────────────────────────────────────────────────────────────────
const assignedCount = computed(() => childrenRef.value.filter(c => c.district_id).length)

// Compositable: fractional < GIANT_THRESHOLD (can be composited or placed in a district)
const assignableChildren = computed(() =>
    childrenRef.value.filter(c => !isGiantChild(c))
)

// Giants: fractional >= GIANT_THRESHOLD (must drill down — cannot form a district here)
const giantChildren = computed(() =>
    childrenRef.value.filter(c => isGiantChild(c))
)

// ── Read-only list (phone, tablet, television, car) ───────────────────────────
// One row for each district at this level, then one row for each place that has its
// own districts one level down. The rows read what the page already holds.
const readOnlyPlaceId = ref(null)   // the place row that was tapped last
const readOnlyRows = computed(() => [
    ...districtsRef.value.map(d => ({
        id:         d.id,
        name:       d.name || t('c_personal.mro_unnamed'),
        seats:      d.seats,
        population: d.population > 0
            ? d.population
            : (d.members ?? []).reduce((s, m) => s + (m.population ?? 0), 0),
        color:      districtFillColor(d.color_index),
    })),
    ...giantChildren.value.map(c => ({
        id:         `place:${c.id}`,
        placeId:    c.id,
        name:       c.name,
        seats:      seatsOf(c),
        population: c.population,
        note:       t('c_personal.mro_has_own_districts'),
        canOpen:    true,
    })),
])
const readOnlySelectedId = computed(() =>
    selectedDistrictId.value ?? (readOnlyPlaceId.value ? `place:${readOnlyPlaceId.value}` : null)
)

// Move the map to the shapes of one district. Copies of a shape that sit a whole world
// to the east or west are left out, so the view never zooms out to the whole planet.
function fitLayersNear(layers) {
    if (!_map) return
    let bounds = null
    for (const layer of layers) {
        let b = null
        try { b = layer.getBounds() } catch (_) { continue }
        if (!b?.isValid?.()) continue
        if (!bounds) { bounds = L.latLngBounds(b.getSouthWest(), b.getNorthEast()); continue }
        if (Math.abs(b.getCenter().lng - bounds.getCenter().lng) < 180) bounds.extend(b)
    }
    if (bounds?.isValid()) showBounds(bounds, { padding: [60, 60], maxZoom: 8 })
}

// A tap on a row: mark it and move the map to it. Nothing is saved.
// The arrows of a remote only mark the row; the map slides to it when it is out of sight.
function focusReadOnlyRow(row, pressed = true) {
    _closer = pressed
    try { markReadOnlyRow(row) } finally { _closer = true }
}
let _closer = true
function showBounds(bounds, options) {
    if (_closer) _map.fitBounds(bounds, options)
    else if (!_map.getBounds().intersects(bounds)) _map.panTo(bounds.getCenter())
}
function markReadOnlyRow(row) {
    if (row.placeId) {
        selectedDistrictId.value = null
        readOnlyPlaceId.value = row.placeId
        restyleAll()
        fitLayersNear(copiesOf(row.placeId).slice(0, 1))
        return
    }
    readOnlyPlaceId.value = null
    selectedDistrictId.value = row.id
    restyleAll()
    const dist = districtsRef.value.find(x => x.id === row.id)
    if ((dist?.members ?? []).length > 0) panMapToDistrict(row.id)
    else fitLayersNear((_readOnlyDistrictLayers.get(row.id) ?? []).map(entry => entry.layer))
}

// "Open" on a place row goes one level down, the same as a tap on that place on the map.
function openReadOnlyRow(row) {
    if (row.placeId) drillTo(row.placeId)
}

// The screen changed to a mode without the editors (a window made narrow, or a mode set
// by hand): close any edit that is open, so no half-made change is left on the map.
watch(hasEditors, (on) => {
    if (on) return
    cancelEdit()
    discardAutoseedPlan()
    if (drawMode.value) exitDrawMode()
    clearAutoStepTimer()
    mapSelectorOpen.value = false
    newMapFormOpen.value  = false
    massToolPanel.value   = null
})

// ── Optimal district configuration hint ───────────────────────────────────────
// Giants (frac >= 9.5) are excluded from the pool upfront — their seats appear
// as a bare number in the label because they must be drilled into, not composed.
// Expansion singles: non-giant children whose rounded seats exceed maxAllowed for
// the current compositable split. These CAN form valid 1-jur districts, so they
// are tracked by seat count in `expansionGroups` and rendered in parens (not bare).
const optimalConfig = computed(() => {
    const n = props.scope_seats
    if (!n || n < SEAT_FLOOR) return null

    const giants     = giantChildren.value
    const giantSeats = giants.reduce((sum, c) => sum + seatsOf(c), 0)
    const giantCount = giants.length

    let pool            = [...assignableChildren.value]
    let poolSeats       = n - giantSeats
    const expansionGroups = {}   // seats → count; shown in parens in the label

    for (let iter = 0; iter < 20; iter++) {
        if (poolSeats < SEAT_FLOOR || pool.length === 0) break
        const dMin = Math.ceil(poolSeats / SEAT_CEILING)
        const dMax = Math.floor(poolSeats / SEAT_FLOOR)
        if (dMin > dMax) break

        let best = null
        for (let d = dMin; d <= dMax; d++) {
            const q = Math.floor(poolSeats / d), r = poolSeats % d
            // Min average Droop threshold (lower = more politically diverse):
            // balanced partition = r districts of size q+1 (threshold 1/(q+2)) +
            // (d−r) of size q (1/(q+1)); the average rewards larger districts and
            // penalises a small-district outlier. Tie-break toward fewer districts.
            const t = (r / (q + 2) + (d - r) / (q + 1)) / d
            if (!best || t < best.t - 1e-9 || (Math.abs(t - best.t) < 1e-9 && d < best.d)) best = { d, q, r, t }
        }
        if (!best) break

        const maxAllowed = best.q + (best.r > 0 ? 1 : 0)
        const newLarge   = pool.filter(c => seatsOf(c) > maxAllowed)
        if (newLarge.length === 0) {
            return { ...best, expansionGroups, giantCount, giantSeats }
        }
        // Peel expansion singles out — group by rounded seat count
        for (const c of newLarge) {
            const s = seatsOf(c)
            expansionGroups[s] = (expansionGroups[s] ?? 0) + 1
        }
        const newLargeSeats = newLarge.reduce((sum, c) => sum + seatsOf(c), 0)
        poolSeats -= newLargeSeats
        pool       = pool.filter(c => seatsOf(c) <= maxAllowed)
    }

    // Fallback after loop exhausted
    if (poolSeats >= SEAT_FLOOR) {
        const dMin = Math.ceil(poolSeats / SEAT_CEILING), dMax = Math.floor(poolSeats / SEAT_FLOOR)
        if (dMin <= dMax) {
            let best = null
            for (let d = dMin; d <= dMax; d++) {
                const q = Math.floor(poolSeats / d), r = poolSeats % d
                // Min average Droop threshold (lower = more diverse); see main loop above.
                const t = (r / (q + 2) + (d - r) / (q + 1)) / d
                if (!best || t < best.t - 1e-9 || (Math.abs(t - best.t) < 1e-9 && d < best.d)) best = { d, q, r, t }
            }
            if (best) return { ...best, expansionGroups, giantCount, giantSeats }
        }
    }
    // Floor exception: compositable jurisdictions remain but poolSeats < floor — they
    // can't form a valid district normally, but must still be placed in one.
    // Use the ACTUAL apportioned seat count (poolSeats), not the floor value.
    // The Constitutional Flag already shows the floor enforcement; Optimal shows
    // the mathematical ideal so the gap between Optimal and Current reveals the
    // overcount caused by the floor.  RHS stays at scope_seats.
    if (pool.length > 0 && poolSeats > 0 && poolSeats < SEAT_FLOOR) {
        expansionGroups[poolSeats] = (expansionGroups[poolSeats] ?? 0) + 1
    }
    return { d: 0, q: 0, r: 0, expansionGroups, giantCount, giantSeats }
})

// ── Suboptimal target — same algorithm as optimalConfig but scoped to the REMAINING
// unassigned pool (compositable children not yet in any committed district).
// Giant seats are subtracted from the budget the same way as in optimalConfig —
// they cannot be composed at this scope level regardless of assignment status.
// Returns { d, q, r, expansionGroups, assignedSeats, giantSeats } or null.
const suboptimalConfig = computed(() => {
    // Pool = unassigned compositable children (not yet in any committed district)
    const pool = childrenRef.value.filter(c =>
        !isGiantChild(c) && !c.district_id
    )
    const assignedSeats = seatCountableDistricts.value.reduce((s, d) => s + d.seats, 0)
    // Giant seats must always be excluded — they're never compositable at this scope.
    // (Same treatment as optimalConfig; failing to subtract them causes inflated pool budgets.)
    const giantSeats    = giantChildren.value.reduce((s, c) => s + seatsOf(c), 0)
    const poolSeats0    = (props.scope_seats ?? 0) - assignedSeats - giantSeats
    // Allow poolSeats0 in (0, floor) — those jurisdictions still need a floor-exception district.
    // Only skip when pool is empty (nothing left to district) or budget is fully exhausted.
    if (pool.length === 0 || poolSeats0 <= 0) return null

    let remainingPool     = [...pool]
    let poolSeats         = poolSeats0
    const expansionGroups = {}   // seats → count; shown in parens (same as optimalConfig)

    for (let iter = 0; iter < 20; iter++) {
        if (poolSeats < SEAT_FLOOR || remainingPool.length === 0) break
        const dMin = Math.ceil(poolSeats / SEAT_CEILING)
        const dMax = Math.floor(poolSeats / SEAT_FLOOR)
        if (dMin > dMax) break
        let best = null
        for (let d = dMin; d <= dMax; d++) {
            const q = Math.floor(poolSeats / d), r = poolSeats % d
            // Min average Droop threshold (lower = more politically diverse):
            // balanced partition = r districts of size q+1 (threshold 1/(q+2)) +
            // (d−r) of size q (1/(q+1)); the average rewards larger districts and
            // penalises a small-district outlier. Tie-break toward fewer districts.
            const t = (r / (q + 2) + (d - r) / (q + 1)) / d
            if (!best || t < best.t - 1e-9 || (Math.abs(t - best.t) < 1e-9 && d < best.d)) best = { d, q, r, t }
        }
        if (!best) break
        const maxAllowed = best.q + (best.r > 0 ? 1 : 0)
        const newLarge   = remainingPool.filter(c => seatsOf(c) > maxAllowed)
        if (newLarge.length === 0) return { ...best, expansionGroups, assignedSeats, giantSeats }
        for (const c of newLarge) {
            const s = seatsOf(c)
            expansionGroups[s] = (expansionGroups[s] ?? 0) + 1
        }
        const newLargeSeats = newLarge.reduce((s, c) => s + seatsOf(c), 0)
        poolSeats    -= newLargeSeats
        remainingPool = remainingPool.filter(c => seatsOf(c) <= maxAllowed)
    }
    // Fallback after loop exhausted
    if (poolSeats >= SEAT_FLOOR) {
        const dMin = Math.ceil(poolSeats / SEAT_CEILING), dMax = Math.floor(poolSeats / SEAT_FLOOR)
        if (dMin <= dMax) {
            let best = null
            for (let d = dMin; d <= dMax; d++) {
                const q = Math.floor(poolSeats / d), r = poolSeats % d
                // Min average Droop threshold (lower = more diverse); see main loop above.
                const t = (r / (q + 2) + (d - r) / (q + 1)) / d
                if (!best || t < best.t - 1e-9 || (Math.abs(t - best.t) < 1e-9 && d < best.d)) best = { d, q, r, t }
            }
            if (best) return { ...best, expansionGroups, assignedSeats, giantSeats }
        }
    }
    // Floor exception: remaining pool can't reach floor seats but still needs a district.
    // Use actual apportioned seat count (poolSeats), not the floor value — the
    // Constitutional Flag shows the enforcement; Suboptimal shows the math.
    if (remainingPool.length > 0 && poolSeats > 0 && poolSeats < SEAT_FLOOR) {
        expansionGroups[poolSeats] = (expansionGroups[poolSeats] ?? 0) + 1
        return { d: 0, q: 0, r: 0, expansionGroups, assignedSeats, giantSeats }
    }
    return null
})

// Fractional distance from the suboptimal target range.
// Uses the raw fractional pending total — NOT integer-rounded — so guidance arrows
// remain meaningful while accumulating partial seats toward the target.
// Target range: [q, q+1] when r > 0, or exactly q when r === 0.
// Returns Infinity (→ neutral ↔ arrows) when d === 0 (floor-exception scope or no
// compositable target), since the district count concept doesn't apply there.
// Returns 0 when frac is already inside the range.
function distFromSuboptimalTarget(frac) {
    const cfg = suboptimalConfig.value
    if (!cfg || cfg.d === 0) return Infinity    // no compositable target → neutral
    const { q, r } = cfg
    const hi = q + (r > 0 ? 1 : 0)
    if (frac >= q && frac <= hi) return 0       // in valid range
    return frac < q ? q - frac : frac - hi      // below or above range
}

// Shared builder: "(3 × 6) + (1 × 7) + (2 × 9) + 297 = 358"
// compGroups      = [{ count, seats }] multi-jur compositable groups (shown in parens)
// expansionGroups = { seats: count }  single-jur expansion districts + committed districts
//                   (shown in parens — valid districts at this level, not drill-down giants)
// bareSeats       = true-giant seat total (bare number — cannot be districted at this level)
// total           = the = N terminal value
//
// All paren groups are merged by seat count so same-size entries consolidate cleanly.
function buildEquationLabel(compGroups, expansionGroups, bareSeats, total) {
    // Merge all in-parens sources by seat count
    const merged = {}
    for (const g of (compGroups ?? [])) {
        merged[g.seats] = (merged[g.seats] ?? 0) + g.count
    }
    for (const [s, c] of Object.entries(expansionGroups ?? {})) {
        merged[Number(s)] = (merged[Number(s)] ?? 0) + Number(c)
    }
    const parts = Object.entries(merged)
        .sort(([a], [b]) => Number(a) - Number(b))
        .filter(([, c]) => c > 0)
        .map(([seats, count]) => `(${count} \u00d7 ${seats})`)
        .join(' + ')
    const lhs = bareSeats > 0
        ? (parts ? `${parts} + ${bareSeats}` : `${bareSeats}`)
        : parts
    return lhs ? `${lhs} = ${total}` : `0 = ${total}`
}

// Optimal label: expansion singles and floor-exception districts shown in parens;
// true-giant seats shown as bare number.  RHS is the actual achievable total —
// normally equals scope_seats, but exceeds it when a floor exception is unavoidable.
const optimalLabel = computed(() => {
    const cfg = optimalConfig.value
    if (!cfg) return null
    const { d, q, r, expansionGroups, giantSeats } = cfg
    const hasContent = d > 0
        || Object.values(expansionGroups ?? {}).some(c => c > 0)
        || (giantSeats ?? 0) > 0
    if (!hasContent) return null

    const compGroups = []
    if (d > 0) {
        if (d - r > 0) compGroups.push({ count: d - r, seats: q })
        if (r > 0)     compGroups.push({ count: r,     seats: q + 1 })
    }
    // Compute actual achievable total (may exceed scope_seats on floor exception)
    const compTotal = compGroups.reduce((s, g) => s + g.count * g.seats, 0)
    const expTotal  = Object.entries(expansionGroups ?? {}).reduce((s, [seats, c]) => s + Number(seats) * Number(c), 0)
    const total     = compTotal + expTotal + (giantSeats ?? 0)
    return buildEquationLabel(compGroups, expansionGroups ?? {}, giantSeats ?? 0, total)
})

// Suboptimal label: best achievable distribution for the REMAINING unassigned pool.
// Committed districts appear in parens (they ARE valid districts, not drill-down giants).
// Bare number = true giant seats only — same semantics as Optimal.
// Hidden when it matches Optimal (nothing committed yet) or when null.
const suboptimalLabel = computed(() => {
    const cfg = suboptimalConfig.value
    if (!cfg) return null
    const { d, q, r, expansionGroups, giantSeats } = cfg

    // True giants are the only bare-number term (can't be districted at this scope)
    const bareSeats = giantSeats ?? 0

    const compGroups = []
    if (d > 0) {
        if (d - r > 0) compGroups.push({ count: d - r, seats: q })
        if (r > 0)     compGroups.push({ count: r,     seats: q + 1 })
    }

    // Already-committed districts shown in parens alongside expansion singles —
    // NOT lumped into the bare-number pile (which would make them look like giants)
    const allExpansion = { ...(expansionGroups ?? {}) }
    for (const dist of seatCountableDistricts.value) {
        allExpansion[dist.seats] = (allExpansion[dist.seats] ?? 0) + 1
    }

    const hasContent = d > 0
        || Object.values(allExpansion).some(c => c > 0)
        || bareSeats > 0
    if (!hasContent) return null

    // Compute actual achievable total (may exceed scope_seats on floor exception)
    const compTotal = compGroups.reduce((s, g) => s + g.count * g.seats, 0)
    const expTotal  = Object.entries(allExpansion).reduce((s, [seats, c]) => s + Number(seats) * Number(c), 0)
    const total     = compTotal + expTotal + bareSeats

    const label = buildEquationLabel(compGroups, allExpansion, bareSeats, total)
    // Suppress when identical to optimalLabel — no progress yet, nothing to show
    return label === optimalLabel.value ? null : label
})

// Current label: same equation format but using actual created districts.
// For floor-override districts, uses the mathematical seat count (rounded fractional sum
// of members) rather than the stored floor-enforced value — the Constitutional Flag
// already surfaces the floor enforcement; this label shows the apportionment math.
const currentConfigLabel = computed(() => {
    const cfg = optimalConfig.value
    if (!cfg) return null

    // Seats committed inside giants by drilling down (child_assigned_seats is injected by PHP).
    // We only count giants because assignable children are captured via districtsRef instead.
    const committedGiantSeats = giantChildren.value
        .reduce((s, c) => s + (c.child_assigned_seats ?? 0), 0)

    // For floor-override districts, derive the mathematical seat count from member fractions.
    // All other districts: use stored d.seats (already correct).
    const effectiveSeats = (d) => {
        if (d.floor_override) {
            const fracTotal = (d.members ?? []).reduce((s, m) => s + (m.fractional_seats ?? 0), 0)
            return Math.round(fracTotal)
        }
        return d.seats
    }

    const createdSeats = seatCountableDistricts.value.reduce((s, d) => s + effectiveSeats(d), 0)
    const total = createdSeats + committedGiantSeats

    if (total === 0) return '0 = 0'

    // Build seat-count groups using the effective (mathematical) seat count
    const countMap = {}
    for (const d of seatCountableDistricts.value) {
        const s = effectiveSeats(d)
        countMap[s] = (countMap[s] || 0) + 1
    }
    const groups = Object.entries(countMap)
        .sort((a, b) => Number(a[0]) - Number(b[0]))
        .map(([seats, count]) => ({ count, seats: Number(seats) }))

    // committedGiantSeats rendered as a bare number (drill-down giants, same as Optimal)
    return buildEquationLabel(groups, {}, committedGiantSeats, total)
})

// ── Constitutional validation flags ───────────────────────────────────────────
const flagIndex = computed(() => ({
    overageIds:    new Set((props.flags?.deep_overages    ?? []).map(o => o.scope_id)),
    incompleteIds: new Set((props.flags?.incomplete_scopes ?? []).map(s => s.scope_id)),
}))

const hasAnyFlag = computed(() =>
    !!(props.flags?.cap
    || props.flags?.floor_exceptions?.length
    || props.flags?.deep_overages?.length
    || props.flags?.incomplete_scopes?.length)
)

const hardFlagCount = computed(() =>
    (props.flags?.cap ? 1 : 0)
    + (props.flags?.deep_overages?.length ?? 0)
    + (props.flags?.incomplete_scopes?.length ?? 0)
)

function giantFlagType(id) {
    if (flagIndex.value.overageIds.has(id)) return 'overage'
    return null
}

/**
 * Compute full status for a giant jurisdiction row.
 * progress: 'undistricted' | 'partial' | 'complete'
 * clean: true = complete with no flags (show ✓)
 * overage / incomplete: inherited from child scopes via flagIndex
 */
function giantStatus(giant) {
    const budget   = giant.type_a_apportioned != null
        ? parseInt(giant.type_a_apportioned)
        : Math.round(giant.fractional_seats)   // fallback for root-scope raw fracs
    const assigned = giant.child_assigned_seats ?? 0
    const progress = assigned === 0 ? 'undistricted'
                   : assigned >= budget ? 'complete'
                   : 'partial'
    const overage    = flagIndex.value.overageIds.has(giant.id)
    const incomplete = flagIndex.value.incompleteIds.has(giant.id)
    const clean      = progress === 'complete' && !overage && !incomplete
    return { progress, assigned, budget, overage, incomplete, clean }
}

// Pre-computed map of giantId → status so the template calls giantStatus() once per row.
// Rebuilt whenever childrenRef, nestedData, or flagIndex changes.
const giantStatusCache = computed(() => {
    const map = new Map()
    for (const child of childrenRef.value) {
        if (isGiantChild(child)) {
            map.set(child.id, giantStatus(child))
        }
    }
    // Also cover nested giants loaded via toggleExpand
    for (const scopeData of Object.values(nestedData)) {
        for (const g of (scopeData.giants ?? [])) {
            if (!map.has(g.id)) map.set(g.id, giantStatus(g))
        }
    }
    return map
})

// ── Inline giant expansion tree ───────────────────────────────────────────────
const expandedNodes           = reactive({})   // scopeId → true/false (giant nodes)
const nestedData              = reactive({})   // scopeId → { districts: [], giants: [] }
const loadingNodes            = reactive({})   // scopeId → true/false
const expandedNestedDistricts = reactive({})   // district_id → true/false (nested district member expansion)

async function toggleExpand(scopeId) {
    if (expandedNodes[scopeId]) {
        expandedNodes[scopeId] = false
        return
    }
    expandedNodes[scopeId] = true
    if (nestedData[scopeId]) return   // already loaded
    loadingNodes[scopeId] = true
    try {
        const res  = await fetch(`/api/legislatures/${props.legislature.id}/districts-at?scope=${scopeId}&map=${props.active_map?.id ?? ''}`)
        if (!res.ok) throw new Error(`HTTP ${res.status}`)
        const data = await res.json()
        nestedData[scopeId] = data
    } catch (err) {
        console.error('toggleExpand failed for scope', scopeId, err)
        // Collapse the node so the row doesn't freeze in "loading…" state
        expandedNodes[scopeId] = false
    } finally {
        loadingNodes[scopeId] = false
    }
}

function toggleNestedDistrict(id) {
    expandedNestedDistricts[id] = !expandedNestedDistricts[id]
}

// Flat list of rows for the sidebar: districts (top-level + nested), member rows, and expandable giant nodes.
// Each row: { type: 'district'|'member'|'giant'|'loading', depth, district?, member?, giant?, nested? }
const sidebarRows = computed(() => {
    const rows = []

    function pushMemberRows(members, depth) {
        for (const m of members) {
            rows.push({ type: 'member', member: m, depth })
        }
    }

    function pushDistricts(districts, depth, nested = false) {
        for (const d of districts) {
            rows.push({ type: 'district', district: d, depth, nested })
            // If this is a nested district and it's expanded, show its members below
            if (nested && expandedNestedDistricts[d.id] && d.members?.length > 0) {
                pushMemberRows(d.members, depth + 1)
            }
        }
    }

    // Split a district list into flat rows and drawn rows grouped by their
    // giant — the same nesting rule applies at EVERY tree level (operator
    // walk 2, 2026-08-28: a leafless giant inside an expansion — city
    // Montréal, city Toronto — must hold its drawn districts too).
    function partitionDrawn(districts) {
        const byGiant = new Map()
        const flat = []
        for (const d of districts) {
            if (d.method === 'drawn' && d.giant_jurisdiction_id) {
                if (!byGiant.has(d.giant_jurisdiction_id)) byGiant.set(d.giant_jurisdiction_id, [])
                byGiant.get(d.giant_jurisdiction_id).push(d)
            } else {
                flat.push(d)
            }
        }
        return { flat, byGiant }
    }

    function pushGiants(giants, depth, drawnMap = drawnByGiant) {
        for (const g of giants) {
            rows.push({ type: 'giant', giant: g, depth })
            if (expandedNodes[g.id]) {
                if (loadingNodes[g.id]) {
                    rows.push({ type: 'loading', depth: depth + 1 })
                } else {
                    const sub = nestedData[g.id]
                    if (sub) {
                        // Nested districts sorted by seats desc by default;
                        // drawn rows re-partition so THIS expansion's sub-giants
                        // hold their own drawn districts.
                        const subDistricts = Array.isArray(sub.districts) ? sub.districts : []
                        const subGiants    = Array.isArray(sub.giants)    ? sub.giants    : []
                        const { flat: subFlat, byGiant: subDrawn } = partitionDrawn(subDistricts)
                        pushDistricts([...subFlat].sort((a, b) => b.seats - a.seats), depth + 1, true)
                        pushGiants(subGiants, depth + 1, subDrawn)
                        // Drawn rows whose giant has no row in this expansion.
                        for (const [, orphans] of subDrawn) {
                            pushDistricts([...orphans].sort((a, b) => a.district_number - b.district_number), depth + 1, true)
                        }
                    }
                }
                drawnMap.delete(g.id)   // expanded view lists them live
            } else {
                const drawn = drawnMap.get(g.id)
                if (drawn?.length) {
                    pushDistricts([...drawn].sort((a, b) => a.district_number - b.district_number), depth + 1, true)
                    drawnMap.delete(g.id)
                }
            }
        }
    }

    // Drawn districts surfaced from descendant leaf giants NEST under their
    // giant instead of listing flat (operator walk fix, 2026-08-28) — the
    // flat mix made big maps unscannable. Group them by giant id; they show
    // under the giant's collapsed row (its expanded view fetches the same
    // districts live, so we hide the summary group then to avoid doubles).
    const drawnByGiant = new Map()
    const flatDistricts = []
    for (const d of districtsRef.value) {
        if (d.method === 'drawn' && d.giant_jurisdiction_id) {
            if (!drawnByGiant.has(d.giant_jurisdiction_id)) drawnByGiant.set(d.giant_jurisdiction_id, [])
            drawnByGiant.get(d.giant_jurisdiction_id).push(d)
        } else {
            flatDistricts.push(d)
        }
    }

    // Build a merged, sorted top-level list of districts + giants.
    // Each entry: { kind: 'district'|'giant', item }
    const dir = sortDir.value === 'asc' ? 1 : -1
    const topLevel = [
        ...flatDistricts.map(d => ({ kind: 'district', item: d })),
        ...giantChildren.value.map(g => ({ kind: 'giant',    item: g })),
    ].sort((a, b) => {
        function val(entry) {
            const { kind, item } = entry
            if (sortKey.value === 'name') return item.name ?? ''
            if (sortKey.value === 'seats') {
                return kind === 'district'
                    ? item.seats
                    : Math.round(item.fractional_seats)
            }
            if (sortKey.value === 'pop') {
                return kind === 'district'
                    ? (item.population > 0 ? item.population : item.members.reduce((s, m) => s + m.population, 0))
                    : item.population
            }
            // frac
            return kind === 'district'
                ? (item.fractional_seats > 0 ? item.fractional_seats : item.members.reduce((s, m) => s + m.fractional_seats, 0))
                : item.fractional_seats
        }
        const va = val(a), vb = val(b)
        if (sortKey.value === 'name') return dir * va.localeCompare(vb)
        return dir * (va - vb)
    })

    for (const entry of topLevel) {
        if (entry.kind === 'district') {
            pushDistricts([entry.item], 0, false)
        } else {
            pushGiants([entry.item], 0)
        }
    }
    // Drawn districts whose giant sits two levels down (no top-level giant
    // row to nest under): group them under a labeled header instead of
    // scattering them through the flat list.
    for (const [, drawn] of drawnByGiant) {
        rows.push({ type: 'drawn-group', name: drawn[0]?.scope_name ?? t('c_legislature_pages.districts.drawn_districts_fallback', 'Drawn districts'), depth: 0 })
        pushDistricts([...drawn].sort((a, b) => a.district_number - b.district_number), 1, true)
    }
    return rows
})

// Unassigned compositable (not yet in any district)
const unassignedAssignable = computed(() =>
    assignableChildren.value.filter(c => !c.district_id)
)

// ── Sortable district list ────────────────────────────────────────────────────
const sortKey = ref('seats')   // 'name' | 'seats' | 'pop' | 'frac'
const sortDir = ref('desc')    // 'asc' | 'desc'

function toggleSort(key) {
    if (sortKey.value === key) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
    } else {
        sortKey.value = key
        sortDir.value = key === 'name' ? 'asc' : 'desc'
    }
}

function sortIndicator(key) {
    if (sortKey.value !== key) return ''
    return sortDir.value === 'asc' ? ' ↑' : ' ↓'
}

const isRootScope = computed(() =>
    props.scope.id === props.legislature.root_jurisdiction_id
)

// First child of root for district naming: at depth ≥ 2, ancestors[1] is the first child
// of root (e.g. USA when drilling into California). At root or depth-1 this equals scope.id.
const effectiveScopeId = computed(() =>
    isRootScope.value
        ? props.scope.id
        : (props.ancestors[1]?.id ?? props.scope.id)
)

// ── Pending seat preview (for new-district and edit modes) ────────────────────
const pendingFractionalTotal = computed(() => {
    let total = 0
    // Add pending additions
    for (const jid of pendingAdd.value) {
        const c = childrenRef.value.find(x => x.id === jid)
        if (c) total += c.fractional_seats
    }
    // When editing existing district: add existing members (minus pending removes)
    if (editingDistrictId.value && editingDistrictId.value !== 'new') {
        const editDist = districtsRef.value.find(d => d.id === editingDistrictId.value)
        for (const m of editDist?.members ?? []) {
            if (!pendingRemove.value.has(m.id)) total += m.fractional_seats
        }
    }
    return total
})
// Remaining seat budget for non-giant compositable pool (quota cap takes precedence over floor)
const remainingBudget = computed(() => {
    const giantSeats     = giantChildren.value.reduce((s, c) => s + seatsOf(c), 0)
    const committedSeats = seatCountableDistricts.value.reduce((s, d) => s + d.seats, 0)
    return Math.max(0, (props.scope_seats ?? 0) - giantSeats - committedSeats)
})
const pendingSeats = computed(() => {
    // Nearest rounding clamped to the constitutional [floor, ceiling] range
    // (the operator's seating law — mirrors the server).
    // Was previously hardcoded as Math.max(5, ...) — now scales with operator-set
    // floor (e.g. with floor=3 a frac of 3.08 rounds to 3, not 5).
    const natural = Math.max(SEAT_FLOOR, Math.min(SEAT_CEILING, Math.round(pendingFractionalTotal.value)))
    const budget  = remainingBudget.value
    // When remaining budget is less than the constitutional floor, the budget wins
    return budget > 0 && budget < natural ? budget : natural
})
// Valid: composite sum < GIANT_THRESHOLD (would round to ≤ 9 seats)
const pendingValid = computed(() =>
    pendingAdd.value.size === 0 && pendingRemove.value.size === 0
        ? true
        : pendingFractionalTotal.value < GIANT_THRESHOLD
)
// Floor override needed: total < FLOOR_BOUNDARY frac but we allow it (unavoidable cases)
const pendingFloor = computed(() =>
    (pendingAdd.value.size > 0 || pendingRemove.value.size > 0) &&
    pendingFractionalTotal.value < FLOOR_BOUNDARY
)

// ── Rounding readiness ────────────────────────────────────────────────────────
// True when all compositable jurisdictions are assigned AND all districts have valid fracs.
// Signals the user they can now drill into giants.
const roundingReady = computed(() =>
    // seatCountableDistricts: drawn descendant rows have no members — they would
    // read as frac 0 and wrongly veto readiness at composite scopes.
    unassignedAssignable.value.length === 0 &&
    seatCountableDistricts.value.length > 0 &&
    seatCountableDistricts.value.every(d =>
        d.members.reduce((s, m) => s + m.fractional_seats, 0) >= FLOOR_BOUNDARY
    )
)

// ── Helpers ───────────────────────────────────────────────────────────────────
function seatColor(seats) {
    // Mirrors seatClass() — scales color bands with [floor, ceiling].
    if (!seats) return '#64748b'
    const mid = Math.max(SEAT_FLOOR + 1, SEAT_CEILING - 2)
    if (seats <= SEAT_FLOOR) return '#93c5fd'  // blue-300
    if (seats <= mid)        return '#34d399'  // emerald-400
    return '#f59e0b'                           // amber-400
}
function seatClass(seats) {
    // Color bands scale with the constitutional [floor, ceiling] range.
    // At default 5/9: ≤5 blue, ≤7 emerald, ≥8 amber (matches legacy).
    // At 3/7:         ≤3 blue, ≤5 emerald, ≥6 amber.
    if (!seats) return 'text-gray-300'
    const mid = Math.max(SEAT_FLOOR + 1, SEAT_CEILING - 2)
    if (seats <= SEAT_FLOOR) return 'text-blue-400'
    if (seats <= mid)        return 'text-emerald-400'
    return 'text-amber-400'
}
function formatPop(n) {
    // Null-safe: a missing field must render as a dash, never throw —
    // a TypeError inside a template aborts Vue's patch and freezes the
    // whole panel at its last paint (the "stuck at Proposing…" bug).
    if (n == null || Number.isNaN(n)) return '—'
    // PRECISION (operator order 2026-09-02): the sidebar rounded 2,361 and
    // 1,806 both to "2K" and hid a 30% difference behind a 9/7 split.
    // Below a million the exact figure shows; above it, two decimals.
    if (n >= 1_000_000_000) return compactText(n, 2)
    if (n >= 1_000_000)     return compactText(n, 2)
    return localeFmt.number(Math.round(n))
}
function pct(n, total, decimals = 1) {
    if (!total || total <= 0) return '0%'
    return percentText(n / total * 100, decimals)
}
// ── Session heartbeat ─────────────────────────────────────────────────────
// Drawing sessions run for hours; a light ping keeps the session warm while
// the tab lives (visibilitychange fires on wake → immediate ping). CSRF for
// every mutation rides csrfHeaders() (cookie-first — Laravel refreshes the
// XSRF-TOKEN cookie on EVERY response, so it survives session rotation and
// app restarts; the old page-baked token raced the wake-up heartbeat and
// 419'd the first autoseed click after an idle gap).
let _heartbeatTimer = null
async function sessionHeartbeat() {
    try {
        await fetch('/api/session/heartbeat', { headers: { Accept: 'application/json' } })
    } catch (e) { /* offline — the next tick retries */ }
}
function _onVisibleHeartbeat() {
    if (document.visibilityState === 'visible') sessionHeartbeat()
}

// A 419 response is a session-expiry HTML page, not JSON — name it honestly
// instead of the generic fallback. The heartbeat above makes this rare
// (laptop-sleep past the session lifetime is the residual case).
function apiError(resp, err, fallback) {
    if (resp.status === 419) return t('c_legislature_pages_b.type_b_districts.session_expired')
    return (err.citation ? `[${err.citation}] ` : '') + (err.error ?? fallback)
}
function showStatus(type, text, ms = 3500) {
    clearTimeout(statusTimer)
    statusMsg.value = { type, text }
    statusTimer = setTimeout(() => { statusMsg.value = null }, ms)
}

// ── Map management helpers ─────────────────────────────────────────────────────
// Resolve a jurisdiction id → slug from whatever the current page already knows
// (scope, its children, the ancestor chain). Returns null when unknown — callers
// fall back to the raw UUID and the backend's dual-accept route canonicalizes it
// to the slug form via a 302.
function slugForScope(scopeId) {
    if (!scopeId) return null
    if (scopeId === props.scope?.id) return props.scope?.slug ?? null
    const c = (props.children ?? []).find(x => x.id === scopeId)
    if (c?.slug) return c.slug
    const a = (props.ancestors ?? []).find(x => x.id === scopeId)
    if (a?.slug) return a.slug
    return null
}

// Build a human-facing mapper URL. Path uses the legislature's slug (= its root
// jurisdiction slug); scope uses the target's slug when known. Root scope omits
// ?scope entirely for the clean canonical form. Preserves map + setup params so
// wizard mode (?setup=1) and a non-active map survive drill-down navigation.
//
// STICKY MAP SELECTION: every in-page navigation (drillTo, wizard steps,
// breadcrumbs, drill arrows, post-mutation reloads) funnels through here. An
// explicit mapId wins; otherwise stay on the map this page is displaying
// (props.active_map echoes the server's resolution of ?map=); as a last
// resort re-read ?map= straight off the URL (covers a momentarily null/stale
// active_map prop, e.g. mid partial-reload). Dropping the param would make
// the server fall back to the ACTIVE map — the silent map-switch that caused
// the draft re-mint loop. Only confirmDeleteMap intentionally drops it (the
// displayed map itself was deleted), via a hand-built URL, not this helper.
function mapUrl(scopeId, mapId) {
    const urlMap  = new URLSearchParams(window.location.search).get('map')
    const mid     = mapId !== undefined ? mapId : (props.active_map?.id ?? urlMap)
    const legPath = props.legislature.slug ?? props.legislature.id
    const isRoot  = scopeId === props.legislature.root_jurisdiction_id
    const q = []
    if (!isRoot) q.push(`scope=${slugForScope(scopeId) ?? scopeId}`)
    if (mid)     q.push(`map=${mid}`)
    const setup = new URLSearchParams(window.location.search).get('setup')
    if (setup)   q.push(`setup=${setup}`)
    return `/legislatures/${legPath}/districts` + (q.length ? `?${q.join('&')}` : '')
}

function countFlags(flags) {
    if (!flags) return 0
    return (flags.cap ? 1 : 0)
        + (flags.floor_exceptions?.length ?? 0)
        + (flags.ceiling_exceptions?.length ?? 0)
        + (flags.deep_overages?.length ?? 0)
        + (flags.incomplete_scopes?.length ?? 0)
}

function switchMap(mapId) {
    mapSelectorOpen.value = false
    router.visit(mapUrl(props.scope.id, mapId))
}

async function submitNewMap() {
    const name = newMapName.value.trim()
    if (!name || creatingMap.value) return
    creatingMap.value = true
    try {
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/maps`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body:    JSON.stringify({ name }),
            signal:  AbortSignal.timeout(60_000),
        })
        const data = await resp.json()
        if (!resp.ok) {
            showStatus('error', data.error ?? t('c_legislature_pages.districts.err_create_map', 'Failed to create map'))
            creatingMap.value = false
            return
        }
        newMapFormOpen.value = false
        newMapName.value     = ''

        // Pre-fetch wizard steps so we can navigate directly to step 0, skipping
        // the intermediate root-scope load that would otherwise happen if we visited
        // root first and then redirected from onMounted.
        const rootScopeId = props.legislature.root_jurisdiction_id ?? props.scope.id
        let firstStepScopeId = rootScopeId
        try {
            const stepsUrl = `/api/legislatures/${props.legislature.id}/wizard-steps`
                           + `?scope_id=${rootScopeId}&map_id=${data.id}`
            // Timeout: the map already exists at this point — a hung prefetch
            // must not wedge the "Creating…" chip; fall back to root instead.
            const stepsData = await fetch(stepsUrl, { signal: AbortSignal.timeout(15_000) }).then(r => r.json())
            if (stepsData.steps?.length > 0) {
                firstStepScopeId = stepsData.steps[0].scope_id
            }
        } catch (_) { /* silently fall back to root */ }

        // Write wizard-active to localStorage BEFORE navigating so it survives the remount.
        // No newmap flag needed — we're jumping straight to the target scope.
        localStorage.setItem(_wizardLs.active,  '1')
        localStorage.setItem(_wizardLs.lastDir, '1')
        // creatingMap stays true — the router.visit() navigation will unmount this component
        router.visit(mapUrl(firstStepScopeId, data.id))
    } catch (e) {
        console.error('createMap:', e)
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
        creatingMap.value = false
    }
}

async function activateCurrentMap() {
    if (!props.active_map?.id) return
    if (!confirm(t('c_legislature_pages.districts.confirm_activate', { name: props.active_map.name }))) return
    try {
        const resp = await fetch(
            `/api/legislatures/${props.legislature.id}/maps/${props.active_map.id}/activate`,
            { method: 'POST', headers: { ...csrfHeaders() } }
        )
        if (!resp.ok) { showStatus('error', t('c_legislature_pages.districts.err_activate_map', 'Failed to activate map')); return }
        router.visit(mapUrl(props.scope.id))
    } catch (e) {
        console.error('activateMap:', e)
        showStatus('error', t('c_legislature_pages.districts.net_error', 'Network error'))
    }
}

function startRename(map) {
    // The rename input lives INSIDE the selector dropdown — closing it here
    // (the old behavior) made the input vanish and forced a reopen: the
    // recorded "renaming takes a lot of clicks" pain. Keep it open and
    // focus the input.
    renamingMapId.value = map.id
    renameValue.value   = map.name
    nextTick(() => document.getElementById('map-rename-input')?.focus())
}

async function submitRename(mapId) {
    const name = renameValue.value.trim()
    if (!name) { renamingMapId.value = null; return }
    try {
        const resp = await fetch(
            `/api/legislatures/${props.legislature.id}/maps/${mapId}`,
            {
                method:  'PATCH',
                headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
                body:    JSON.stringify({ name }),
            }
        )
        if (!resp.ok) { showStatus('error', t('c_legislature_pages.districts.err_rename_map', 'Failed to rename map')); return }
        renamingMapId.value = null
        // Partial reload — a full router.visit() tore the whole page down
        // (and the map view with it) just to refresh a name.
        router.reload({ only: ['maps', 'active_map'] })
    } catch (e) {
        console.error('renameMap:', e)
        showStatus('error', t('c_legislature_pages.districts.net_error', 'Network error'))
    }
}

function cancelRename() {
    renamingMapId.value = null
    renameValue.value   = ''
}

async function duplicateMap(mapId) {
    copyingMapId.value = mapId
    const srcMap = props.maps.find(m => m.id === mapId)
    const name   = t('c_legislature_pages.districts.copy_of', { name: srcMap?.name ?? t('c_legislature_pages.districts.map_fallback', 'Map') })
    try {
        const resp = await fetch(
            `/api/legislatures/${props.legislature.id}/maps/${mapId}/copy`,
            {
                method:  'POST',
                headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
                body:    JSON.stringify({ name }),
            }
        )
        const data = await resp.json()
        if (!resp.ok) { showStatus('error', data.error ?? t('c_legislature_pages.districts.err_copy_map', 'Failed to copy map')); return }
        router.visit(mapUrl(props.scope.id))
    } catch (e) {
        console.error('duplicateMap:', e)
        showStatus('error', t('c_legislature_pages.districts.net_error', 'Network error'))
    } finally {
        copyingMapId.value = null
    }
}

async function confirmDeleteMap(mapId) {
    deletingMapId.value = null
    try {
        const resp = await fetch(
            `/api/legislatures/${props.legislature.id}/maps/${mapId}`,
            { method: 'DELETE', headers: { ...csrfHeaders() } }
        )
        const data = await resp.json()
        if (!resp.ok) { showStatus('error', data.error ?? t('c_legislature_pages.districts.err_delete_map', 'Failed to delete map')); return }
        // If we deleted the map we're currently viewing, navigate to root (no map param)
        if (mapId === props.active_map?.id) {
            router.visit(`/legislatures/${props.legislature.slug ?? props.legislature.id}/districts`)
        } else {
            router.visit(mapUrl(props.scope.id))
        }
    } catch (e) {
        console.error('deleteMap:', e)
        showStatus('error', t('c_legislature_pages.districts.net_error', 'Network error'))
    }
}

// ── Map layer styling ─────────────────────────────────────────────────────────
// All district fills are ~67% transparent (fillOpacity 0.33) so the Protomaps
// basemap and the optional WorldPop raster show through underneath. Border
// strokes stay at opacity 1.0 to keep boundaries crisp. Hover and selection
// states bump fillOpacity for visual feedback without obscuring the basemap.
const STYLE_UNASSIGNED  = { fillColor: '#94a3b8', fillOpacity: 0.33, color: '#475569', weight: 1, opacity: 1 }
const STYLE_GIANT       = { fillColor: '#7f1d1d', fillOpacity: 0.33, color: '#ef4444', weight: 2, opacity: 1 }
const STYLE_YELLOW      = { fillColor: '#fbbf24', fillOpacity: 0.33, color: '#78350f', weight: 2, opacity: 1 }
const STYLE_RED         = { fillColor: '#f87171', fillOpacity: 0.33, color: '#7f1d1d', weight: 2, opacity: 1 }
const STYLE_GREEN       = { fillColor: '#4ade80', fillOpacity: 0.33, color: '#14532d', weight: 2, opacity: 1 }
const STYLE_HIGHLIGHT   = (fillColor) => ({ fillColor, fillOpacity: 0.55, color: '#fbbf24', weight: 3, opacity: 1 })
const STYLE_NORMAL      = (colorIndex) => ({
    fillColor:   districtFillColor(colorIndex),
    fillOpacity: 0.33,
    color:       '#0f172a',
    weight:      1,
    opacity:     1,
})
// Stealable polygon in edit mode — green-tinted (other district's member, can be reassigned)
const STYLE_STEAL = { fillColor: '#86efac', fillOpacity: 0.33, color: '#22c55e', weight: 1.5, opacity: 0.8 }

function getLayerStyle(jid) {
    const child = childrenRef.value.find(c => c.id === jid)
    if (!child) return STYLE_UNASSIGNED

    // Large jurisdictions that can't be directly assigned — hide if broken into sub-districts,
    // otherwise show same grey as ordinary unassigned polygons.
    if (isGiantChild(child)) {
        if (brokenGiantIds.value.has(child.id)) {
            return { fillOpacity: 0, opacity: 0, weight: 0 }
        }
        if (!child.district_id) return STYLE_UNASSIGNED
    }

    // Edit existing district mode
    if (editingDistrictId.value && editingDistrictId.value !== 'new') {
        const editDist = districtsRef.value.find(d => d.id === editingDistrictId.value)
        const isMember = editDist?.members.some(m => m.id === jid)
        if (pendingRemove.value.has(jid)) return STYLE_RED
        if (pendingAdd.value.has(jid))    return STYLE_YELLOW
        if (isMember)                     return STYLE_GREEN
        // Belongs to a different district → stealable (green-tinted, clickable to reassign)
        if (child.district_id && child.district_id !== editingDistrictId.value) return STYLE_STEAL
        // Unassigned: fall through to STYLE_UNASSIGNED at bottom
    }

    // New district mode — pending selections and stealable polygons
    if (editingDistrictId.value === 'new') {
        if (pendingAdd.value.has(jid)) return STYLE_YELLOW
        if (child.district_id)         return STYLE_STEAL   // stealable from other district
        // Unassigned falls through → STYLE_UNASSIGNED
    }

    // Browse — highlight selected district members
    if (selectedDistrictId.value) {
        const selDist = districtsRef.value.find(d => d.id === selectedDistrictId.value)
        if (selDist?.members.some(m => m.id === jid)) {
            return STYLE_HIGHLIGHT(districtFillColor(selDist.color_index))
        }
    }

    // Default
    if (!child.district_id) return STYLE_UNASSIGNED
    const dist = districtsRef.value.find(d => d.id === child.district_id)
    return STYLE_NORMAL(dist?.color_index ?? 0)
}

// layerByJid[jid] holds an ARRAY of Leaflet layers: the native polygon plus
// its ±360° antimeridian wrap clones. These helpers operate over every copy so
// a restyle/highlight on an antimeridian jurisdiction (Russia, Fiji, NZ) keeps
// all visible copies in sync; bounds-based math reads the native (first) copy.
function copiesOf(jid)    { const v = layerByJid[jid]; return Array.isArray(v) ? v : (v ? [v] : []) }
function nativeLayer(jid) { return copiesOf(jid)[0] ?? null }
function registerCopy(jid, layer) {
    if (!Array.isArray(layerByJid[jid])) layerByJid[jid] = []
    layerByJid[jid].push(layer)
}

function restyleLayer(jid) {
    const style = getLayerStyle(jid)
    for (const layer of copiesOf(jid)) layer.setStyle(style)
}
function restyleAll() {
    for (const jid of Object.keys(layerByJid)) restyleLayer(jid)
}

// ── Sidebar hover → map highlight ────────────────────────────────────────────
function highlightJids(jids) {
    for (const jid of jids) {
        const style = getLayerStyle(jid)
        for (const layer of copiesOf(jid)) {
            layer.setStyle({
                ...style,
                fillOpacity: Math.min((style.fillOpacity ?? 0.33) + 0.2, 0.92),
                weight: Math.max((style.weight ?? 1) + 1, 2),
                color: '#fbbf24',
            })
            layer.bringToFront()
        }
    }
}
function unhighlightJids(jids) {
    for (const jid of jids) restyleLayer(jid)
}

// ── Selection & edit state management ────────────────────────────────────────

/** Pan/zoom the map to fit a district's member polygons. */
function panMapToDistrict(districtId) {
    const dist = districtsRef.value.find(x => x.id === districtId)
    if (!dist || !_map) return
    const bounds = L.latLngBounds([])
    for (const m of dist.members) {
        const layer = nativeLayer(m.id)
        if (layer) try { bounds.extend(layer.getBounds()) } catch (_) {}
    }
    if (bounds.isValid()) showBounds(bounds, { padding: [60, 60], maxZoom: 8 })
}

/** Fit map to show all currently-pending jurisdictions. Used when adding from sidebar during draw mode. */
function fitBoundsToPendingMembers() {
    if (!_map || pendingAdd.value.size === 0) return
    const bounds = L.latLngBounds([])
    for (const jid of pendingAdd.value) {
        const layer = nativeLayer(jid)
        if (layer) try { bounds.extend(layer.getBounds()) } catch (_) {}
    }
    if (bounds.isValid()) _map.fitBounds(bounds, { padding: [60, 60] })
}

/** Scroll the sidebar district list to the row for the given districtId. */
// Active scroll container for the sidebar: sidebarListEl on desktop; the <aside>
// (.lm-sidebar) when a mobile media query makes the list overflow:visible and the
// whole sidebar scrolls as one. scrollBy() on a non-scrolling element is a no-op,
// so map-click auto-scroll must target whichever element actually scrolls.
function sidebarScroller() {
    const list = sidebarListEl.value
    if (!list) return null
    const oy = getComputedStyle(list).overflowY
    return (oy === 'auto' || oy === 'scroll') ? list : (list.closest('.lm-sidebar') || list)
}

function scrollToSidebarRow(districtId) {
    const scroller = sidebarScroller()
    if (!scroller) return
    const el = scroller.querySelector(`[data-district-id="${districtId}"]`)
    if (!el) return
    // On desktop the list scrolls and a sticky sort header (~28px) overlaps its
    // top, so nudge the row below it. In mobile single-scroll the headers are
    // static (no overlap) → no offset.
    const STICKY_HEADER_H = scroller === sidebarListEl.value ? 28 : 0
    const containerTop = scroller.getBoundingClientRect().top
    const rowTop       = el.getBoundingClientRect().top
    const offset       = rowTop - containerTop - STICKY_HEADER_H
    scroller.scrollBy({ top: offset, behavior: 'smooth' })
}

/** Scroll the sidebar so the Unassigned section header (which holds the Create
 *  button and seat-preview pill) is visible at the top of the list area. */
function scrollToUnassignedSection() {
    const scroller = sidebarScroller()
    if (!scroller || !unassignedSectionEl.value) return
    const containerTop = scroller.getBoundingClientRect().top
    const sectionTop   = unassignedSectionEl.value.getBoundingClientRect().top
    scroller.scrollBy({ top: sectionTop - containerTop, behavior: 'smooth' })
}

/**
 * Toggle district selection.
 * fromMap=true  → called from a map polygon click: scroll sidebar, skip pan.
 * fromMap=false → called from a sidebar row click: pan map, skip sidebar scroll.
 */
function toggleSelectDistrict(districtId, fromMap = false) {
    if (editingDistrictId.value) return
    const prev = selectedDistrictId.value
    selectedDistrictId.value = prev === districtId ? null : districtId
    restyleAll()
    if (selectedDistrictId.value) {
        if (fromMap) scrollToSidebarRow(districtId)
        else         panMapToDistrict(districtId)
    }
}

function startEdit(districtId) {
    if (!hasEditors.value) return
    cancelEdit()
    selectedDistrictId.value = districtId
    editingDistrictId.value  = districtId
    restyleAll()
}

function startNewDistrict() {
    if (!hasEditors.value) return
    cancelEdit()
    selectedDistrictId.value = null
    editingDistrictId.value  = 'new'
    restyleAll()
}

function cancelEdit() {
    const wasEditing = editingDistrictId.value
    editingDistrictId.value  = null
    pendingAdd.value         = new Set()
    pendingRemove.value      = new Set()
    deletingDistrictId.value = null
    isSpaceHeld.value        = false
    // Record cancel time so auto-start is suppressed for a brief window afterwards
    _lastCancelTime = Date.now()
    // Reset rubber-band drag state in case the user released the mouse outside the map
    // (e.g. mousedown on map, release on ✕ button) — prevents stale _dragStart and locked dragging
    if (_dragStart !== null) {
        _dragStart    = null
        _dragIsRemove = false
        if (rubberBandEl.value) rubberBandEl.value.style.display = 'none'
        if (_map) _map.dragging.enable()
    }
    if (wasEditing) restyleAll()
}

function togglePendingAdd(jid) {
    if (!hasEditors.value) return
    const s = new Set(pendingAdd.value)
    if (s.has(jid)) s.delete(jid)
    else            s.add(jid)
    pendingAdd.value = s
    restyleLayer(jid)
    // If the user just deselected the last member while creating a new district,
    // treat it as an implicit cancel (same as pressing ✕)
    if (editingDistrictId.value === 'new' && s.size === 0) {
        cancelEdit()
    }
}

function togglePendingRemove(jid) {
    if (!hasEditors.value) return
    const s = new Set(pendingRemove.value)
    if (s.has(jid)) s.delete(jid)
    else            s.add(jid)
    pendingRemove.value = s
    restyleLayer(jid)
}

// ── Unassigned click handler ──────────────────────────────────────────────────
function handleUnassignedClick(child, fromSidebar = false) {
    if (!hasEditors.value) return
    // Only compositable (non-giant) jurisdictions can be added
    if (isGiantChild(child)) return
    if (!editingDistrictId.value) {
        // Browse mode: auto-start draw mode and pre-select this jurisdiction.
        // Guard: if cancel was just fired (within CANCEL_DEBOUNCE_MS), do not re-enter draw mode.
        if (Date.now() - _lastCancelTime < CANCEL_DEBOUNCE_MS) return
        startNewDistrict()
    }
    togglePendingAdd(child.id)
    // When triggered from the sidebar: scroll to show the Create button,
    // and zoom the map to show all currently-pending members
    if (fromSidebar) {
        scrollToUnassignedSection()
        fitBoundsToPendingMembers()
    }
}

// ── Navigation ────────────────────────────────────────────────────────────────
function drillTo(jid) {
    router.visit(mapUrl(jid))
}

/** From stats-panel district links: focus in-scope districts without a reload; navigate for others. */
function focusDistrictFromStats(scopeId, districtId) {
    if (scopeId === props.scope.id) {
        selectedDistrictId.value = districtId
        panMapToDistrict(districtId)
        scrollToSidebarRow(districtId)
    } else {
        drillTo(scopeId)
    }
}

// ── Wizard Stepper ────────────────────────────────────────────────────────────

async function loadWizardSteps() {
    wizardLoading.value = true
    try {
        let url = `/api/legislatures/${props.legislature.id}/wizard-steps?scope_id=${props.scope.id}`
        if (props.active_map?.id) url += `&map_id=${props.active_map.id}`
        const data = await fetch(url).then(r => r.json())
        wizardSteps.value        = data.steps ?? []
        wizardCurrentIndex.value = data.current_index ?? 0
    } catch (e) {
        console.error('wizardSteps:', e)
        showStatus('error', t('c_legislature_pages.districts.err_wizard_sequence', 'Failed to load wizard sequence'))
    } finally {
        wizardLoading.value = false
    }
}

// (activateWizard/deactivateWizard removed 2026-07-17 — caller-less legacy of
// the pre-always-visible stepper. Their wizardActive flag was still gating the
// auto-step tick, which killed every countdown on its first second.)

// ── Auto-step timer ───────────────────────────────────────────────────────────

function startAutoStepTimer() {
    if (!hasEditors.value) return
    clearAutoStepTimer()
    if (!wizardAutoStep.value) return
    wizardAutoCountdown.value = wizardAutoDelay.value
    _autoStepTimer = setInterval(() => {
        // Self-terminate if auto-step was turned off externally (user unchecks
        // the box mid-countdown). NOTE 2026-07-17: this used to ALSO require
        // wizardActive — a flag only the caller-less legacy activateWizard()
        // ever set true — so on any fresh box the countdown died on its FIRST
        // tick. That was the whole "Auto Step doesn't work, period" bug: the
        // stepper became always-visible, but the timer kept gating on the
        // retired activation flag.
        if (!wizardAutoStep.value) {
            clearAutoStepTimer()
            return
        }
        // HOLD (don't tick down) while any seed/commit is in flight — the
        // countdown must never advance the wizard mid-operation. This is what
        // makes arming the timer early (toggle-on, plain navigation) safe.
        if (massToolRunning.value || massJobRunning.value || autoseedBusy.value || autoseedCommitBusy.value) {
            return
        }
        wizardAutoCountdown.value--
        if (wizardAutoCountdown.value <= 0) {
            clearAutoStepTimer()
            wizardStepForward()
        }
    }, 1000)
}

function clearAutoStepTimer() {
    if (_autoStepTimer !== null) {
        clearInterval(_autoStepTimer)
        _autoStepTimer = null
    }
    wizardAutoCountdown.value = 0
}

// ── Auto-seed + skip-seeded — shared logic run after every step landing ──────
// Leaf-aware completeness for the CURRENT stop. On a childless leaf giant the
// composite probe (no unassigned assignable children) is VACUOUSLY true — no
// children exist — so a leaf counts as complete only once drawn districts
// consume the whole seat budget (remainingBudget arithmetic: scope_seats −
// giant seats − committed seats; a leaf has no children, so it reduces to
// scope_seats − drawn).
const scopeComplete = computed(() =>
    isLeafGiantScope.value
        ? districtsRef.value.length > 0 && remainingBudget.value <= 0
        : unassignedAssignable.value.length === 0
)

// Returns true if we navigated away (skip fired), false if we stayed.
// onMounted calls this after wizard bootstrap; the scope watch calls it too.
async function runWizardAutoActions() {
    if (!hasEditors.value) return false
    // Capture completion state BEFORE auto-seed so skip-seeded only fires when
    // the scope was already complete on arrival — not because we just seeded it.
    const wasAlreadyComplete = scopeComplete.value

    // Auto-seed: only run if there is actually something to seed.
    // Returns false immediately so the user can review the seeded result before
    // the auto-step timer (if on) fires and advances to the next scope.
    if (wizardAutoSeed.value && !wasAlreadyComplete) {
        if (isLeafGiantScope.value) {
            // Childless leaf: nothing to compose — propose + accept the lines
            // plan instead (its own reload/repaint path). On a non-draft map
            // it reports an error and stays put — it never mints a draft.
            await runLeafAutoseed()
        } else {
            await runMassReseed('map_view_unassigned', null, /* silent */ true)
            await nextTick()           // let Vue flush updated props into computeds
            await reinitMapLayers()    // repaint map with the newly created districts
        }
        return false   // seeded — stay on scope for review
    }

    // Skip-seeded: advance only if scope was already complete on arrival.
    // Chaining across multiple complete scopes works naturally because each
    // drillTo() remounts the component and onMounted runs this function again.
    if (wizardSkipSeeded.value && wasAlreadyComplete) {
        const next = wizardCurrentIndex.value + _wizardLastDir
        if (next >= 0 && next < wizardSteps.value.length) {
            localStorage.setItem(_wizardLs.justStepped, '1')   // gate auto-actions on next mount
            wizardCurrentIndex.value = next
            drillTo(wizardSteps.value[next].scope_id)
            return true   // navigated away — caller should NOT start auto-step timer
        }
    }

    // All-done halt: if we're sitting on the final wizard step (root scope,
    // last element of wizardSteps) and COVERAGE is total — every scope
    // composited, every leaf giant fully drawn — the sweep is finished.
    //
    // Two corrections from the USA run (2026-08-23, "the stepper keeps going"):
    // 1. DONE is a COVERAGE question, not a quality one. The old guard also
    //    demanded zero cap/overage flags, so a fully drawn map carrying a
    //    quality flag could never satisfy it and the modulo wrap cycled the
    //    ring forever. Quality flags live in Map Quality; they don't mean
    //    "keep stepping".
    // 2. Turn the OPERATOR'S CHECKBOX off, not just this cycle's timer.
    //    Returning true skipped one re-arm, but Auto Step stayed checked and
    //    any later navigation's countdown resumed the carousel. The
    //    wizardAutoStep watcher persists the uncheck and clears the timer.
    const isFinalStep    = wizardCurrentIndex.value === wizardSteps.value.length - 1
    const noIncomplete   = (props.flags?.incomplete_scopes?.length ?? 0) === 0
    // flags.undrawn_leaf_giants (additive) counts leaf giants MAP-WIDE that
    // still lack a full drawn set — absence (older payload) reads as OK.
    const noUndrawnLeaves = (props.flags?.undrawn_leaf_giants ?? 0) === 0
    // flags.incomplete_scopes is leaf-blind (backend residual): an undrawn
    // leaf giant never registers there. Require the CURRENT stop's leaf-aware
    // completeness too before declaring the sweep done.
    if (isFinalStep && noIncomplete && noUndrawnLeaves && scopeComplete.value) {
        const qualityClean = !props.flags?.cap && (props.flags?.deep_overages?.length ?? 0) === 0
        if (wizardAutoStep.value) wizardAutoStep.value = false
        showStatus('success', qualityClean
            ? t('c_legislature_pages.districts.toast_map_complete', 'Map complete — every scope districted. Auto Step off.')
            : t('c_legislature_pages.districts.toast_map_flags', 'Map fully drawn — Auto Step off. Quality flags remain (see Map Quality).'))
        return true   // skip startAutoStepTimer() in the caller
    }

    return false  // staying at this scope — caller may start auto-step timer
}

function wizardGoToIndex(idx) {
    if (idx < 0 || idx >= wizardSteps.value.length) return
    clearAutoStepTimer()   // cancel any running countdown before navigating
    _wizardLastDir = idx > wizardCurrentIndex.value ? 1 : -1
    localStorage.setItem(_wizardLs.lastDir, String(_wizardLastDir))
    wizardCurrentIndex.value = idx
    localStorage.setItem(_wizardLs.justStepped, '1')   // signals onMounted to run auto-actions
    drillTo(wizardSteps.value[idx].scope_id)
    // auto-seed, skip-seeded, and auto-step timer restart in onMounted bootstrap
}

function wizardStepForward() {
    const n = wizardSteps.value.length
    if (n === 0) return
    wizardGoToIndex((wizardCurrentIndex.value + 1) % n)
}
function wizardStepBackward() {
    const n = wizardSteps.value.length
    if (n === 0) return
    wizardGoToIndex((wizardCurrentIndex.value - 1 + n) % n)
}

function wizardStepUp() {
    // Go to the immediate parent scope in the wizard sequence (or via ancestors fallback)
    const parent = props.ancestors[props.ancestors.length - 2]
    if (!parent) return
    const idx = wizardSteps.value.findIndex(s => s.scope_id === parent.id)
    if (idx >= 0) wizardGoToIndex(idx)
    else          drillTo(parent.id)
}

// ── District CRUD API calls ───────────────────────────────────────────────────

// ── Phase H — manual draw mode (split-line bisection OR freeform polygon) ─────
function enterDrawMode() {
    if (!hasEditors.value) return
    if (!_map || !isLeafGiantScope.value) return
    drawMode.value = true
    drawError.value = ''
    if (drawMethod.value === 'polygon') startPolygonTool()
    else                                startSplitTool()
}

function setDrawMethod(m) {
    if (drawMethod.value === m) return
    drawMethod.value = m
    drawProbe.value = null
    splitSides.value = null
    drawError.value = ''
    if (drawMode.value) enterDrawMode()   // re-arm with the chosen tool
}

function exitDrawMode() {
    drawMode.value = false
    drawProbe.value = null
    splitSides.value = null
    drawError.value = ''
    teardownPolygonTool()
    teardownSplitTool()
    // Leaving draw mode returns the unified selector to the last algorithm
    // template (the watch sees a non-manual value with drawMode already false
    // — no recursion).
    if (leafTool.value === 'manual') leafTool.value = autoseedTemplate.value
}

// Split-line — a two-tap interaction. Taps place the two ends; a drag still
// pans and the wheel/pinch still zooms (Leaflet only fires a map 'click' when
// the gesture never crossed its drag threshold), so there is no modal tool to
// fight and touch panning keeps working mid-placement. A tap after a placed
// cut starts a fresh line. doubleClickZoom is parked so the second tap of a
// fast pair can't zoom the map out from under the cut.
function startSplitTool() {
    teardownPolygonTool()
    resetSplit()
    if (_map && !_map.__splitBound) {
        _map.on('click', onSplitTap)
        _map.on('mousemove', onSplitCursor)
        if (_map.doubleClickZoom) _map.doubleClickZoom.disable()
        _map.getContainer().style.cursor = 'crosshair'
        _map.__splitBound = true
    }
}

function teardownSplitTool() {
    if (_map && _map.__splitBound) {
        _map.off('click', onSplitTap)
        _map.off('mousemove', onSplitCursor)
        if (_map.doubleClickZoom) _map.doubleClickZoom.enable()
        _map.getContainer().style.cursor = ''
        _map.__splitBound = false
    }
    resetSplit()
}

// ── Phase 5e — polygon vertex snapping helpers ───────────────────────────────
// Every linear ring (outer + holes — both are snappable boundaries) of a
// GeoJSON geometry, as raw [lng, lat] coordinate arrays.
function _ringsFromGeometry(geom) {
    if (!geom) return []
    if (geom.type === 'Polygon')            return geom.coordinates
    if (geom.type === 'MultiPolygon')       return geom.coordinates.flat()
    if (geom.type === 'GeometryCollection') return (geom.geometries ?? []).flatMap(_ringsFromGeometry)
    return []
}

// Nearest point on any snap ring within SNAP_PX of the given latlng. The
// distance test runs in container-pixel space (latLngToContainerPoint), so a
// GeoJSON ring closes itself (first point repeated last) — no wrap segment.
function _snapLatLng(latlng) {
    if (!_map || _snapRings.length === 0) return { latlng, snapped: false }
    const p = _map.latLngToContainerPoint(latlng)
    let best = null
    let bestDist = SNAP_PX
    for (const ring of _snapRings) {
        let prev = null
        for (const ll of ring) {
            const pt = _map.latLngToContainerPoint(ll)
            if (prev) {
                const cand = L.LineUtil.closestPointOnSegment(p, prev, pt)
                const d = p.distanceTo(cand)
                if (d <= bestDist) { bestDist = d; best = cand }
            }
            prev = pt
        }
    }
    return best
        ? { latlng: _map.containerPointToLatLng(best), snapped: true }
        : { latlng, snapped: false }
}

function _clearSnapMarker() {
    if (_snapMarker && _map) _map.removeLayer(_snapMarker)
    _snapMarker = null
}

function _polygonDrawHandler() {
    return _drawControl?._toolbars?.draw?._modes?.polygon?.handler ?? null
}

// Amber feedback dot while the polygon tool is engaged: shown when the cursor
// is within snap range (and Alt isn't held). Also keeps _snapAltHeld current
// so the click that follows honors the escape hatch.
function _onPolySnapCursor(e) {
    _snapAltHeld = !!e.originalEvent?.altKey
    const h = _polygonDrawHandler()
    if (!h?._enabled || _snapAltHeld) { _clearSnapMarker(); return }
    const r = _snapLatLng(e.latlng)
    if (!r.snapped) { _clearSnapMarker(); return }
    if (_snapMarker) {
        _snapMarker.setLatLng(r.latlng)
    } else {
        _snapMarker = L.circleMarker(r.latlng, {
            radius: 6, color: '#f59e0b', fillColor: '#fbbf24', fillOpacity: 0.9,
            weight: 2, interactive: false,
        }).addTo(_map)
    }
}

// Freeform polygon — kept as a secondary method (Leaflet.draw, top-left).
function startPolygonTool() {
    teardownSplitTool()
    if (!_drawnItems) _drawnItems = new L.FeatureGroup().addTo(_map)
    // reinitMapLayers()'s layer sweep detaches _drawnItems (post-commit
    // repaint) without nulling the handle — re-attach or every shape staged
    // after a commit lands in a detached group and never shows.
    else if (!_map.hasLayer(_drawnItems)) _drawnItems.addTo(_map)
    if (!_drawControl) {
        _drawControl = new L.Control.Draw({
            position: 'topleft',   // top-right is the legend toggles
            draw: {
                polygon: { allowIntersection: false, showArea: false, shapeOptions: { color: '#fbbf24', weight: 2 } },
                polyline: false, rectangle: false, circle: false, marker: false, circlemarker: false,
            },
            edit: { featureGroup: _drawnItems, remove: true },
        })
        _map.addControl(_drawControl)
        _map.on(L.Draw.Event.CREATED, onDrawCreated)
        _map.on(L.Draw.Event.EDITED, onDrawEdited)
        // Snap each placed vertex: leaflet-draw 1.0.4 funnels EVERY placement
        // — mouse (_endPoint) and touch (_onTouch) — through the handler's
        // addVertex, so wrapping it once per control instance covers both.
        // Alt (sampled at the last cursor move) disables snapping per click.
        // Throw-or-work: the toolbar path is private API — if a library bump
        // ever moves it, say so in the panel instead of silently not snapping.
        const h = _polygonDrawHandler()
        if (!h || typeof h.addVertex !== 'function') {
            drawError.value = t('c_legislature_pages.districts.err_vertex_snap', 'Vertex snapping unavailable — the drawing library changed underneath this tool.')
            console.error('polygon snap: _toolbars.draw._modes.polygon.handler.addVertex missing (leaflet-draw', L.drawVersion, ')')
        } else if (!h.__snapWrapped) {
            const origAddVertex = h.addVertex
            h.addVertex = function (latlng) {
                const r = _snapAltHeld ? { latlng, snapped: false } : _snapLatLng(latlng)
                return origAddVertex.call(this, r.latlng)
            }
            h.__snapWrapped = true
        }
    }
    // Zero rings = zero snapping with no other symptom. Legitimate while the
    // outline fetch is still in flight on a fresh scope, but if it persists
    // the giant-outline fetch failed — leave a trace for that diagnosis.
    if (_snapRings.length === 0) {
        console.warn('polygon snap: 0 snap rings at tool start (giant outline still loading, or its fetch failed)')
    }
    if (_map && !_map.__polySnapBound) {
        _map.on('mousemove', _onPolySnapCursor)
        _map.__polySnapBound = true
    }
}

function teardownPolygonTool() {
    // Invalidate in-flight probes — a late response must not repaint the
    // readout or restage a clipped layer after the tool is gone (method
    // switch, exit, or scope change all land here).
    _probeSeq++
    _drawnLayer = null
    if (_drawnItems) _drawnItems.clearLayers()
    // Snap feedback must not outlive the mode — clear the dot + cursor hook.
    _clearSnapMarker()
    _snapAltHeld = false
    if (_map && _map.__polySnapBound) {
        _map.off('mousemove', _onPolySnapCursor)
        _map.__polySnapBound = false
    }
    if (_drawControl && _map) {
        _map.removeControl(_drawControl)
        _map.off(L.Draw.Event.CREATED, onDrawCreated)
        _map.off(L.Draw.Event.EDITED, onDrawEdited)
        _drawControl = null
    }
}

function onDrawCreated(e) {
    // One pending piece at a time — a new draw replaces the previous.
    if (_drawnItems) {
        _drawnItems.clearLayers()
        // Guard against reinitMapLayers()'s detach here too — the draw
        // control (and its wrapped handler) survives a repaint, so a shape
        // can arrive while the group is off the map.
        if (_map && !_map.hasLayer(_drawnItems)) _drawnItems.addTo(_map)
    }
    _drawnLayer = e.layer
    _drawnItems.addLayer(_drawnLayer)
    probeDrawnLayer()
}

function onDrawEdited() {
    probeDrawnLayer()
}

async function probeDrawnLayer() {
    if (!_drawnLayer) return
    const seq = ++_probeSeq
    drawBusy.value = true
    drawError.value = ''
    try {
        const geom = _drawnLayer.toGeoJSON().geometry
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/population-probe`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ scope_id: props.scope.id, geojson: geom }),
        })
        if (seq !== _probeSeq) return   // a newer probe superseded this one
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            drawError.value = apiError(resp, err, t('c_legislature_pages.districts.err_probe', 'Probe failed.'))
            drawProbe.value = null
            return
        }
        const data = await resp.json()
        if (seq !== _probeSeq) return   // superseded while the body streamed
        drawProbe.value = data
        // The server clips a partially-outside polygon to the giant and echoes
        // the clipped geometry — restage it so the shape on screen, the
        // readout, and the eventual commit are all the SAME polygon (draw()
        // clips identically server-side; this is belt and braces). No
        // re-probe: the echoed stats already describe the clipped shape.
        if (data.clipped && data.geometry && _drawnItems) {
            const clipped = L.geoJSON(data.geometry, {
                style: { color: '#fbbf24', weight: 2, fillColor: '#fbbf24', fillOpacity: 0.2 },
            }).getLayers()[0]
            if (clipped) {
                _drawnItems.clearLayers()
                _drawnLayer = clipped
                _drawnItems.addLayer(_drawnLayer)
            }
        }
    } catch (e) {
        if (seq === _probeSeq) { drawError.value = t('c_legislature_pages.districts.err_probe', 'Probe failed.'); drawProbe.value = null }
    } finally {
        if (seq === _probeSeq) drawBusy.value = false
    }
}

const drawCommitReady = computed(() =>
    !!drawProbe.value && drawProbe.value.in_band && drawProbe.value.contiguous && drawProbe.value.within_giant
)

async function commitDraw() {
    if (!_drawnLayer || !drawCommitReady.value || drawBusy.value || !canDraw.value) return
    if (!drawTargetIsDraft.value) {
        drawError.value = t('c_legislature_pages.districts.toast_edits_draft', 'Drawing edits a draft plan — pick or create one with the [+] beside the MAP selector.')
        return
    }
    drawBusy.value = true
    drawError.value = ''
    try {
        const geom = _drawnLayer.toGeoJSON().geometry
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/subdivisions/draw`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ scope_id: props.scope.id, map_id: props.active_map.id, geojson: geom }),
            signal: AbortSignal.timeout(60_000),
        })
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            drawError.value = apiError(resp, err, t('c_legislature_pages.districts.err_commit', 'Commit failed.'))
            return
        }
        // Persisted: clear the pending piece, repaint the revealed layer (now
        // includes the new sub-district), and refresh the sidebar counts.
        const data = await resp.json().catch(() => ({}))
        _pushUndo(t('c_legislature_pages_b.type_b_districts.undo_drawn', 'drawn district'), [data.district?.district_id])
        if (_drawnItems) _drawnItems.clearLayers()
        _drawnLayer = null
        drawProbe.value = null
        await reloadThenRepaint()   // fresh props FIRST, repaint second (tab-away bug)
    } catch (e) {
        drawError.value = t('c_legislature_pages.districts.err_commit', 'Commit failed.')
    } finally {
        drawBusy.value = false
    }
}

// Phase 5e — fill remainder: the server computes the giant minus every drawn
// district and returns the leftover polygon; it is staged EXACTLY like a
// hand-drawn piece (same _drawnLayer + probe readout + Commit district path),
// so the operator still reviews band/contiguity before committing.
const remainderBusy = ref(false)
async function fillRemainder() {
    if (!_map || remainderBusy.value || drawBusy.value) return
    remainderBusy.value = true
    drawError.value = ''
    try {
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/subdivisions/remainder`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ scope_id: props.scope.id, map_id: props.active_map?.id ?? null }),
            signal: AbortSignal.timeout(60_000),
        })
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            drawError.value = apiError(resp, err, t('c_legislature_pages.districts.err_fill', 'Fill remainder failed.'))
            return
        }
        const data  = await resp.json()
        const layer = L.geoJSON(data.geometry, {
            style: { color: '#fbbf24', weight: 2, fillColor: '#fbbf24', fillOpacity: 0.2 },
        }).getLayers()[0]
        if (!layer) { drawError.value = t('c_legislature_pages.districts.err_fill_geometry', 'Fill remainder returned no geometry.'); return }
        // reinitMapLayers() detaches _drawnItems from the map — re-attach so
        // the staged remainder is actually visible before its commit.
        if (!_drawnItems) _drawnItems = new L.FeatureGroup().addTo(_map)
        else if (!_map.hasLayer(_drawnItems)) _drawnItems.addTo(_map)
        onDrawCreated({ layer })   // same staging as a hand draw → probe → Commit district
    } catch (e) {
        drawError.value = e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.err_fill_timeout', 'Fill remainder timed out — try again.')
            : t('c_legislature_pages.districts.err_fill', 'Fill remainder failed.')
    } finally {
        remainderBusy.value = false
    }
}

function resetSplit() {
    _splitPts = []
    splitArmed.value = false
    splitSides.value = null
    if (_splitLine && _map) { _map.removeLayer(_splitLine); _splitLine = null }
    for (const m of _splitMarkers) { if (_map) _map.removeLayer(m) }
    _splitMarkers = []
}

function _splitDot(latlng) {
    // Non-interactive: the second tap may land right next to the first dot and
    // must reach the map, not get swallowed by the dot's own hit path.
    return L.circleMarker(latlng, { radius: 5, color: '#fbbf24', fillColor: '#fbbf24', fillOpacity: 1, weight: 1, interactive: false }).addTo(_map)
}

// Tap where the cut starts, tap where it ends. Leaflet suppresses 'click' for
// any gesture that crossed its drag threshold, so pans and pinches can never
// place a point and dragging.disable() is never needed.
function onSplitTap(e) {
    if (drawMethod.value !== 'split' || !drawMode.value) return
    if (_splitPts.length >= 2) resetSplit()   // a tap after a placed cut starts over
    if (_splitPts.length === 0) {
        _splitPts = [e.latlng]
        splitArmed.value = true
        _splitMarkers.push(_splitDot(e.latlng))
        _splitLine = L.polyline([e.latlng, e.latlng], { color: '#fbbf24', weight: 3, dashArray: '6 4' }).addTo(_map)
        return
    }
    // Second tap — but not a double-tap on the first point (screen-space check:
    // 15 m of latlng distance means nothing when zoomed out to a whole country).
    if (_map.latLngToContainerPoint(_splitPts[0]).distanceTo(_map.latLngToContainerPoint(e.latlng)) < 10) return
    _splitPts = [_splitPts[0], e.latlng]
    splitArmed.value = false
    _splitLine.setLatLngs(_splitPts)
    _rebuildSplitHandles()
    probeSplit()
}

// Rubber-band: while armed, the pending line follows the mouse. Touch has no
// hover — there the line stays anchored on the first dot until the second tap.
function onSplitCursor(e) {
    if (!splitArmed.value || !_splitLine) return
    _splitLine.setLatLngs([_splitPts[0], e.latlng])
}

function _splitMidpoint() {
    const [a, b] = _splitPts
    return L.latLng((a.lat + b.lat) / 2, (a.lng + b.lng) / 2)
}

// One drag handle: a 44px invisible hit area around a 14px visible dot. The
// marker's own Draggable captures its pointer events, so dragging a handle
// never pans the map, and its 'click' is stopped so a clean tap on a handle
// never places a new point.
function _splitHandleMarker(latlng, mid = false) {
    const icon = L.divIcon({
        className: 'split-handle',
        html: `<span class="split-handle-dot${mid ? ' split-handle-dot--mid' : ''}"></span>`,
        iconSize: [44, 44],
        iconAnchor: [22, 22],
    })
    const m = L.marker(latlng, { icon, draggable: true, keyboard: false, zIndexOffset: 1200 }).addTo(_map)
    m.on('click', L.DomEvent.stop)
    return m
}

// Once both ends are placed the cut gets three handles: one per endpoint plus
// a mid-line handle that translates the whole cut. Every dragend re-probes.
function _rebuildSplitHandles() {
    for (const m of _splitMarkers) { if (_map) _map.removeLayer(m) }
    _splitMarkers = []
    if (_splitPts.length !== 2) return
    const mid  = _splitHandleMarker(_splitMidpoint(), true)
    const ends = _splitPts.map((p, i) => {
        const h = _splitHandleMarker(p)
        h.on('drag', () => {
            _splitPts[i] = h.getLatLng()
            if (_splitLine) _splitLine.setLatLngs(_splitPts)
            mid.setLatLng(_splitMidpoint())
        })
        h.on('dragend', () => probeSplit())
        return h
    })
    let from = null   // dragstart snapshot — the delta moves both endpoints together
    mid.on('dragstart', () => { from = { at: mid.getLatLng(), pts: _splitPts.map(p => L.latLng(p.lat, p.lng)) } })
    mid.on('drag', () => {
        if (!from) return
        const cur  = mid.getLatLng()
        const dLat = cur.lat - from.at.lat
        const dLng = cur.lng - from.at.lng
        _splitPts = from.pts.map(p => L.latLng(p.lat + dLat, p.lng + dLng))
        if (_splitLine) _splitLine.setLatLngs(_splitPts)
        ends.forEach((h, i) => h.setLatLng(_splitPts[i]))
    })
    mid.on('dragend', () => { from = null; probeSplit() })
    _splitMarkers = [...ends, mid]
}

// Escape cancels an armed first point (or clears a placed cut) — same cleanup
// path as the panel's reset, so no dot survives leaving split mode.
function _onSplitEscape(e) {
    if (e.key !== 'Escape' || !drawMode.value || drawMethod.value !== 'split') return
    if (_splitPts.length === 0) return
    resetSplit()
}

async function probeSplit() {
    if (_splitPts.length !== 2) return
    const seq = ++_probeSeq
    drawBusy.value = true
    drawError.value = ''
    try {
        const line = { type: 'LineString', coordinates: _splitPts.map(p => [p.lng, p.lat]) }
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/split-probe`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ scope_id: props.scope.id, line }),
        })
        if (seq !== _probeSeq) return
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            drawError.value = apiError(resp, err, t('c_legislature_pages.districts.err_probe', 'Probe failed.'))
            splitSides.value = null
            return
        }
        splitSides.value = await resp.json()
    } catch (e) {
        if (seq === _probeSeq) { drawError.value = t('c_legislature_pages.districts.err_probe', 'Probe failed.'); splitSides.value = null }
    } finally {
        if (seq === _probeSeq) drawBusy.value = false
    }
}

const splitCommitReady = computed(() => !!splitSides.value && splitSides.value.both_in_band)
const splitHint = computed(() =>
    splitArmed.value
        ? t('c_legislature_pages.districts.split_hint_end', 'Tap the end of the cut — Esc cancels')
        : drawBusy.value
            ? t('c_legislature_pages.districts.measuring', 'Measuring…')
            : splitSides.value
                ? t('c_legislature_pages.districts.split_hint_adjust', 'Drag the dots to adjust — tap elsewhere to start over')
                : t('c_legislature_pages.districts.split_hint_start', 'Tap the start of the cut, then tap the end. Drag the dots to adjust.')
)

// Slide the hand-placed line to the nearest in-band balance (the human picks
// the direction, the server binary-searches the perpendicular offset). The
// returned line replaces the blade in place; sides update without a re-probe.
async function snapToBalance() {
    if (_splitPts.length !== 2 || snapBusy.value || drawBusy.value) return
    snapBusy.value = true
    drawError.value = ''
    try {
        const line = { type: 'LineString', coordinates: _splitPts.map(p => [p.lng, p.lat]) }
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/split-balance`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ scope_id: props.scope.id, line }),
        })
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            drawError.value = apiError(resp, err, t('c_legislature_pages.districts.err_snap', 'Snap failed.'))
            return
        }
        const data   = await resp.json()
        const coords = data.line.coordinates
        _splitPts = [coords[0], coords[coords.length - 1]].map(c => L.latLng(c[1], c[0]))
        if (_splitLine) _splitLine.setLatLngs(_splitPts)
        _rebuildSplitHandles()
        splitSides.value = { ...splitSides.value, sides: data.sides, both_in_band: data.both_in_band }
    } catch (e) {
        drawError.value = t('c_legislature_pages.districts.err_snap', 'Snap failed.')
    } finally {
        snapBusy.value = false
    }
}

async function commitSplit() {
    if (_splitPts.length !== 2 || !splitCommitReady.value || drawBusy.value || snapBusy.value || !canDraw.value) return
    if (!drawTargetIsDraft.value) { drawError.value = t('c_legislature_pages.districts.toast_edits_draft', 'Drawing edits a draft plan — pick or create one with the [+] beside the MAP selector.'); return }
    drawBusy.value = true
    drawError.value = ''
    try {
        const line = { type: 'LineString', coordinates: _splitPts.map(p => [p.lng, p.lat]) }
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/split-commit`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({ scope_id: props.scope.id, map_id: props.active_map.id, line }),
            signal: AbortSignal.timeout(60_000),
        })
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            drawError.value = apiError(resp, err, t('c_legislature_pages.districts.err_commit', 'Commit failed.'))
            return
        }
        const data = await resp.json().catch(() => ({}))
        _pushUndo(t('c_legislature_pages_b.type_b_districts.undo_split', 'split cut'), (data.districts ?? []).map(d => d.district_id))
        resetSplit()
        await reloadThenRepaint()   // fresh props FIRST, repaint second (tab-away bug)
    } catch (e) {
        drawError.value = t('c_legislature_pages.districts.err_commit', 'Commit failed.')
    } finally {
        drawBusy.value = false
    }
}

// NOTE (operator ruling): the drawer NEVER creates maps. Draft creation lives
// only at the map controls — the [+] beside the MAP selector (submitNewMap).
// The old createDraftHere() silent-minting affordance was removed.

// ── Autoseed-lines proposal (Phase 5b) ───────────────────────────────────────
const autoseedSeatTotal = computed(() =>
    (autoseedPlan.value?.districts ?? []).reduce((s, d) => s + d.seats, 0)
)

async function previewAutoseedLines() {
    if (autoseedBusy.value) return
    autoseedBusy.value = true
    autoseedError.value = ''
    try {
        // A fetch has NO default timeout: a request that lands while the
        // stack is mid-restart can pend forever, freezing the button at
        // "Proposing…" with no error. Degrade honestly instead.
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/autoseed-lines/preview`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            // map_id pins existing_districts (the replace offer) to the plan
            // actually displayed — without it the server falls back to the
            // active→newest-draft resolution, which can differ under ?map=.
            body: JSON.stringify({ scope_id: props.scope.id, template: autoseedTemplate.value, map_id: props.active_map?.id ?? null }),
            // County-scale giants (LA: 10,600 km²) legitimately spend ~10-30s
            // building their population grid on FIRST preview (cached after).
            // The old 60s cap aborted the fetch mid-compute — the "waited a
            // long time, then failed" report.
            signal: AbortSignal.timeout(300_000),
        })
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            autoseedError.value = apiError(resp, err, t('c_legislature_pages.districts.err_autoseed_preview', 'Autoseed preview failed.'))
            return
        }
        const plan = await resp.json()
        // Pin the RESPONSE's template on the plan — commit must send what was
        // previewed even if the picker moves while the proposal is open.
        autoseedPlan.value = { ...plan, template: plan.template ?? autoseedTemplate.value }
        renderAutoseedOverlay(plan)
    } catch (e) {
        autoseedError.value = e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.err_autoseed_timeout', 'The proposal timed out — the server may still be starting. Try again.')
            : t('c_legislature_pages.districts.err_autoseed_preview', 'Autoseed preview failed.')
    } finally {
        autoseedBusy.value = false
    }
}

// Proposal overlay: one translucent fill per proposed district (same palette +
// opacity as the revealed sub-district layer) plus each cut as a dashed blade.
// Colors are POSITIONAL by design — a pre-commit proposal has no committed
// color_index yet; the adjacency-aware indices arrive with the commit reload.
// Non-interactive so map clicks pass through, like the leaf-giant outline.
function renderAutoseedOverlay(plan) {
    if (!_map) return
    clearAutoseedOverlay()
    const group = new L.FeatureGroup()
    ;(plan.districts ?? []).forEach((d, i) => {
        const color = districtFillColor(i)
        L.geoJSON(d.geometry, {
            interactive: false,
            style: { fillColor: color, fillOpacity: 0.33, color, weight: 1, opacity: 1 },
        }).addTo(group)
    })
    for (const cut of plan.cuts ?? []) {
        L.geoJSON(cut.line, {
            interactive: false,
            style: { color: '#fbbf24', weight: 2.5, dashArray: '6 4', opacity: 0.9 },
        }).addTo(group)
    }
    // Community-cells plans carry no cuts — the fills above show the shapes
    // and each generator seed gets a small dot so the operator sees the anchors.
    for (const s of plan.seeds ?? []) {
        L.circleMarker([s.lat, s.lng], {
            interactive: false,
            radius: 4, color: '#111827', weight: 1.5,
            fillColor: '#fbbf24', fillOpacity: 1,
        }).addTo(group)
    }
    group.addTo(_map)
    _autoseedLayers = group
}

function clearAutoseedOverlay() {
    if (_autoseedLayers && _map) _map.removeLayer(_autoseedLayers)
    _autoseedLayers = null
}

function discardAutoseedPlan() {
    autoseedPlan.value  = null
    autoseedError.value = ''
    clearAutoseedOverlay()
}

// replace: committing over live drawn districts 422s unless the operator
// explicitly opted in — the panel button sends it only when the preview
// reported existing_districts > 0, the stepper only on partial rework.
async function acceptAutoseedPlan({ replace = false } = {}) {
    if (!autoseedPlan.value || autoseedCommitBusy.value || !canDraw.value) return
    if (!drawTargetIsDraft.value) { autoseedError.value = t('c_legislature_pages.districts.err_accept_draft', 'Accepting edits a draft plan — pick or create one with the [+] beside the MAP selector.'); return }
    autoseedCommitBusy.value = true
    autoseedError.value = ''
    try {
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/autoseed-lines/commit`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body: JSON.stringify({
                scope_id:  props.scope.id,
                map_id:    props.active_map.id,
                plan_hash: autoseedPlan.value.plan_hash,
                // The plan's template, never the picker's live value — a
                // mismatch 422s with 'Plan changed…' by design.
                template:  autoseedPlan.value.template,
                ...(replace ? { replace: true } : {}),
            }),
            // The commit recomputes the plan AND re-measures each filed piece
            // at full raster resolution — a county-scale giant needs minutes,
            // not the old 60s.
            signal: AbortSignal.timeout(300_000),
        })
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            autoseedError.value = apiError(resp, err, t('c_legislature_pages.districts.err_commit', 'Commit failed.'))
            return
        }
        const data = await resp.json().catch(() => ({}))
        const ids  = data.district_ids ?? []
        _pushUndo(t('c_legislature_pages_b.type_b_districts.undo_autoseed', { n: ids.length }), ids)
        discardAutoseedPlan()
        await reloadThenRepaint()   // fresh props FIRST, repaint second (tab-away bug)
    } catch (e) {
        autoseedError.value = t('c_legislature_pages.districts.err_commit', 'Commit failed.')
    } finally {
        autoseedCommitBusy.value = false
    }
}

// Wizard-stepper leaf branch: a childless leaf giant has nothing to compose,
// so its auto-seed is the lines autoseeder — propose with the persisted
// template, then accept in one pass. Requires the SELECTED map to already be
// a draft: it never creates one and never navigates (draft creation lives at
// the map controls only — operator ruling: no silent drafts).
async function runLeafAutoseed() {
    if (autoseedBusy.value || autoseedCommitBusy.value || autoseedPlan.value) return
    // Never fire on a complete leaf — mirrors the caller's wasAlreadyComplete
    // guard so a direct call can't silently replace a finished set.
    if (scopeComplete.value) return
    if (!canDraw.value) {
        showStatus('error', t('c_legislature_pages.districts.toast_draw_locked', 'Drawing files F-ELB-008 — requires a seated election-board member (R-08).'))
        return
    }
    if (!drawTargetIsDraft.value) {
        // The accept endpoint refuses a non-draft target. Do NOT mint a draft
        // here — report and stay put; the operator picks or creates one via
        // the [+] beside the MAP selector.
        showStatus('error', t('c_legislature_pages.districts.toast_autoseed_skipped', 'Autoseed skipped — the selected map is not a draft. Pick or create one with the [+] beside the MAP selector.'))
        return
    }
    await previewAutoseedLines()
    if (!autoseedPlan.value) {
        showStatus('error', autoseedError.value || t('c_legislature_pages.districts.err_autoseed_preview', 'Autoseed preview failed.'))
        return
    }
    // Partial rework: this path only runs when the leaf is INCOMPLETE, so any
    // existing drawn districts must be retired for the plan to fit — opt in
    // to replace. Older previews without existing_districts fall back to the
    // local drawn-row count.
    const hasExisting = (autoseedPlan.value.existing_districts ?? districtsRef.value.length) > 0
    await acceptAutoseedPlan({ replace: hasExisting })
    // Failure leaves the proposal open for manual review; surface it as a
    // toast too, since the operator may be watching the stepper, not the panel.
    if (autoseedError.value) showStatus('error', autoseedError.value)
}

// ── Post-commit repaint (2026-07-17 — the "tab-away" bug) ────────────────────
// Every commit path used to `await reinitMapLayers()` and then fire an
// UN-awaited router.reload(): Leaflet repainted from STALE props, the fresh
// districts arrived silently afterwards, and nothing re-rendered — the new
// district only appeared after some later navigation (the operator's
// tab-away/tab-back). Order it deterministically: fresh props FIRST (awaited
// partial reload), repaint SECOND.
async function reloadThenRepaint(only = ['flags', 'stats', 'maps', 'active_map', 'children', 'districts', 'scope_seats']) {
    await new Promise(resolve => router.reload({ only, onFinish: resolve }))
    await nextTick()          // flush the fresh props into computeds
    await reinitMapLayers()   // repaint Leaflet from the fresh state
}

// ── Undo last commit (split / polygon / autoseed accept) ─────────────────────
function _pushUndo(label, ids) {
    ids = (ids ?? []).filter(Boolean)
    if (ids.length) undoStack.value.push({ label, ids })
}

// Deletes the district(s) the most recent commit created, newest id first, via
// the same DELETE endpoint as Disband. Partial failure keeps the undeleted ids
// on the stack so the operator can retry; the map is repainted either way.
async function undoLastCommit() {
    const entry = undoStack.value[undoStack.value.length - 1]
    if (!entry || undoBusy.value) return
    const n = entry.ids.length
    if (!window.confirm(t('c_legislature_pages.districts.confirm_undo_n', { label: entry.label, n }, n))) return
    undoBusy.value = true
    try {
        while (entry.ids.length) {
            const id   = entry.ids[entry.ids.length - 1]
            const resp = await fetch(
                `/api/legislatures/${props.legislature.id}/districts/${id}`,
                { method: 'DELETE', headers: { ...csrfHeaders() },
                  signal: AbortSignal.timeout(60_000) }
            )
            if (!resp.ok) {
                const err = await resp.json().catch(() => ({}))
                showStatus('error', apiError(resp, err, t('c_legislature_pages.districts.err_undo', 'Undo failed — some districts may remain.')))
                break
            }
            entry.ids.pop()
        }
        if (entry.ids.length === 0) {
            undoStack.value = undoStack.value.slice(0, -1)
            showStatus('success', t('c_legislature_pages.districts.toast_undid', { label: entry.label }))
        }
        await reloadThenRepaint()   // fresh props FIRST, repaint second (tab-away bug)
    } catch (e) {
        console.error('undoLastCommit:', e)
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error_undo', 'Network error during undo'))
    } finally {
        undoBusy.value = false
    }
}

async function createDistrictFromPending() {
    if (pendingAdd.value.size === 0 || savingEdit.value || !pendingValid.value) return
    savingEdit.value = true
    const jids = [...pendingAdd.value]
    try {
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/districts`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body:    JSON.stringify({
                jurisdiction_ids: jids,
                scope_id:        props.scope.id,         // actual scope (validation)
                label_scope_id:  effectiveScopeId.value, // first child of root (naming)
                map_id:          props.active_map?.id ?? null,
            }),
            // A fetch has NO default timeout — a server hiccup (e.g. Redis
            // reload) would wedge the "Creating…" chip forever. Degrade honestly.
            signal:  AbortSignal.timeout(60_000),
        })
        const data = await resp.json()
        if (!resp.ok) { showStatus('error', data.error ?? t('c_legislature_pages.districts.err_create_district', 'Failed to create district')); return }

        const d = data.district
        const members = jids.map(jid => {
            const c = childrenRef.value.find(x => x.id === jid)
            return {
                id: jid, name: c?.name ?? '', population: c?.population ?? 0,
                fractional_seats: c?.fractional_seats ?? 0, child_count: c?.child_count ?? 0,
            }
        })
        // Strip stolen jids from any source district and update their recomputed seat counts,
        // then add the new district. Greedy adjacency coloring may shift any
        // sibling's color when a new district joins the scope — server returns
        // the full scope's coloring in `color_indices` so we can sync without
        // a reload.
        const affectedMap  = Object.fromEntries((data.affected_districts ?? []).map(a => [a.id, a]))
        const colorUpdates = data.color_indices ?? {}
        districtsRef.value = [
            ...districtsRef.value.map(existing => {
                const hasStolenMember = jids.some(jid => existing.members.some(m => m.id === jid))
                const affUpdate = affectedMap[existing.id]
                // Always apply server-recomputed color_index (neighbor colors change on every new district)
                const newColor = colorUpdates[existing.id] ?? existing.color_index
                if (hasStolenMember) {
                    const remainingMembers = existing.members.filter(m => !jids.includes(m.id))
                    return {
                        ...existing,
                        members: remainingMembers,
                        fractional_seats: remainingMembers.reduce((s, m) => s + m.fractional_seats, 0),
                        color_index: newColor,
                        // Server-recomputed values win, stats included — without CHR and
                        // contiguity here the source row keeps a stale verdict after
                        // losing the very member that caused it.
                        ...(affUpdate ? {
                            seats: affUpdate.seats,
                            floor_override: affUpdate.floor_override,
                            ...(affUpdate.fractional_seats !== undefined ? { fractional_seats: affUpdate.fractional_seats } : {}),
                            ...(affUpdate.convex_hull_ratio !== undefined ? { convex_hull_ratio: affUpdate.convex_hull_ratio } : {}),
                            ...(affUpdate.is_contiguous !== undefined ? { is_contiguous: affUpdate.is_contiguous } : {}),
                        } : {}),
                    }
                }
                return { ...existing, color_index: newColor }
            }),
            {
                id: d.id, seats: d.seats, floor_override: d.floor_override,
                fractional_seats: d.fractional_seats ?? 0,
                color_index: d.color_index ?? 0,
                status: d.status,
                district_number: d.district_number ?? 0,
                name: d.name ?? '',
                convex_hull_ratio: d.convex_hull_ratio ?? null,
                is_contiguous:     d.is_contiguous     ?? null,
                has_integrity:     d.has_integrity     ?? true,
                members,
            },
        ]
        childrenRef.value = childrenRef.value.map(c =>
            jids.includes(c.id) ? { ...c, district_id: d.id, district_seats: d.seats } : c
        )
        cancelEdit()
        selectedDistrictId.value = d.id
        restyleAll()
        showStatus('success', t('c_legislature_pages.districts.toast_district_created', { seats: d.seats, count: d.seats, jurisdictions: jids.length }))
        // Converge to server truth (2026-08-28 stale-screen fix): the optimistic
        // surgery above gives instant feedback, but only the awaited authoritative
        // reload guarantees the list, counters and layers match the server —
        // the un-awaited {flags,stats} partial left every other prop stale, and
        // any surgery divergence stuck until a manual refresh.
        await reloadThenRepaint()
    } catch (e) {
        console.error('createDistrict:', e)
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
    } finally {
        savingEdit.value = false
    }
}

// ── Work row W-0931: the list way to move a child place between districts ─────
// The list editor shows on a desktop, a tablet and a television. This decides what the page
// SHOWS. The node checks who may change the map (the map.editor gate) and works out the seats.
const hasListEditor = computed(() => mapTools.value.listEditor && props.can_draw !== false)

// The list editor points at a district: mark it and move the map to it. Nothing is saved.
function showListDistrict(districtId) {
    selectedDistrictId.value = districtId
    restyleAll()
    panMapToDistrict(districtId)
}

// Files one move. It is the same act the desktop editor files when a place is added to a
// district: the node takes the place out of its old district, checks the size of the new one,
// and works out the seats of both. The page then reads the districts again from the node.
async function moveByList({ placeId, fromId, toId }) {
    if (savingEdit.value) return
    const from  = districtsRef.value.find(d => d.id === fromId)
    const place = from?.members?.find(m => m.id === placeId)
    if (!place) return
    const req = moveRequest(props.legislature.id, toId, placeId, { labelScopeId: effectiveScopeId.value, mapId: props.active_map?.id ?? null })
    savingEdit.value = true
    try {
        const resp = await fetch(req.url, {
            method:  req.method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...csrfHeaders() },
            body:    JSON.stringify(req.body),
            signal:  AbortSignal.timeout(60_000),
        })
        const data = await resp.json().catch(() => ({}))
        if (!resp.ok) { showStatus('error', data.error ?? data.message ?? t('c_personal.dle_refused'), 8000); return }
        const fromAfter = (data.affected_districts ?? []).find(a => a.id === fromId)
        const toName    = data.district?.name ?? districtsRef.value.find(d => d.id === toId)?.name ?? ''
        cancelEdit()
        await reloadThenRepaint()
        selectedDistrictId.value = toId
        restyleAll()
        showStatus('success', t('c_personal.dle_saved', {
            place: place.name, from: from.name ?? '', fromSeats: fromAfter?.seats ?? '', count: fromAfter?.seats ?? '', to: toName, toSeats: data.district?.seats ?? '',
        }), 8000)
    } catch (e) {
        console.error('moveByList:', e)
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
    } finally {
        savingEdit.value = false
    }
}

async function saveDistrictEdit(districtId) {
    if (savingEdit.value || !pendingValid.value) return
    const add    = [...pendingAdd.value]
    const remove = [...pendingRemove.value]
    if (add.length === 0 && remove.length === 0) { cancelEdit(); return }

    savingEdit.value = true
    try {
        const resp = await fetch(
            `/api/legislatures/${props.legislature.id}/districts/${districtId}/members`,
            {
                method:  'PATCH',
                headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
                body:    JSON.stringify({ add, remove, label_scope_id: effectiveScopeId.value, map_id: props.active_map?.id ?? null }),
                signal:  AbortSignal.timeout(60_000),
            }
        )
        const data = await resp.json()
        if (!resp.ok) { showStatus('error', data.error ?? t('c_legislature_pages.districts.err_save', 'Failed to save')); return }

        const updated = data.district
        const affectedMap2 = Object.fromEntries((data.affected_districts ?? []).map(a => [a.id, a]))
        // Member moves change the scope's adjacency graph; server returns
        // the full scope's greedy 7-coloring so every sibling stays in sync.
        const colorUpdates2 = data.color_indices ?? {}
        districtsRef.value = districtsRef.value.map(d => {
            if (d.id === districtId) {
                // Update the edited district — add new members, remove old ones
                let members = d.members.filter(m => !remove.includes(m.id))
                for (const jid of add) {
                    const c = childrenRef.value.find(x => x.id === jid)
                    if (c) members.push({ id: jid, name: c.name, population: c.population,
                        fractional_seats: c.fractional_seats, child_count: c.child_count })
                }
                return { ...d, seats: updated.seats, floor_override: updated.floor_override,
                    fractional_seats: updated.fractional_seats !== undefined ? updated.fractional_seats : d.fractional_seats,
                    color_index: colorUpdates2[d.id] ?? updated.color_index ?? d.color_index,
                    name: updated.name ?? d.name,
                    convex_hull_ratio: updated.convex_hull_ratio !== undefined ? updated.convex_hull_ratio : d.convex_hull_ratio,
                    is_contiguous:     updated.is_contiguous     !== undefined ? updated.is_contiguous     : d.is_contiguous,
                    has_integrity:     updated.has_integrity     !== undefined ? updated.has_integrity     : (d.has_integrity ?? true),
                    members }
            }
            // Strip stolen jids from source districts and update their recomputed seat counts
            const affUpdate2 = affectedMap2[d.id]
            const newColor   = colorUpdates2[d.id] ?? affUpdate2?.color_index ?? d.color_index
            if (add.length > 0 && d.members.some(m => add.includes(m.id))) {
                const remainingMembers = d.members.filter(m => !add.includes(m.id))
                return {
                    ...d,
                    members: remainingMembers,
                    fractional_seats: remainingMembers.reduce((s, m) => s + m.fractional_seats, 0),
                    color_index: newColor,
                    // Server-recomputed values win, stats included (same fix as the
                    // create handler above).
                    ...(affUpdate2 ? {
                        seats: affUpdate2.seats,
                        floor_override: affUpdate2.floor_override,
                        ...(affUpdate2.fractional_seats !== undefined ? { fractional_seats: affUpdate2.fractional_seats } : {}),
                        ...(affUpdate2.convex_hull_ratio !== undefined ? { convex_hull_ratio: affUpdate2.convex_hull_ratio } : {}),
                        ...(affUpdate2.is_contiguous !== undefined ? { is_contiguous: affUpdate2.is_contiguous } : {}),
                    } : {}),
                }
            }
            // Sibling whose color shifted due to scope-wide re-coloring
            return colorUpdates2[d.id] !== undefined ? { ...d, color_index: newColor } : d
        })
        childrenRef.value = childrenRef.value.map(c => {
            if (remove.includes(c.id)) return { ...c, district_id: null, district_seats: null }
            if (add.includes(c.id))    return { ...c, district_id: districtId, district_seats: updated.seats }
            if (c.district_id === districtId) return { ...c, district_seats: updated.seats }
            return c
        })
        cancelEdit()
        selectedDistrictId.value = districtId
        restyleAll()
        showStatus('success', t('c_legislature_pages.districts.toast_district_updated', { seats: updated.seats }))
        // Converge to server truth (2026-08-28 stale-screen fix): the optimistic
        // surgery above gives instant feedback, but only the awaited authoritative
        // reload guarantees the list, counters and layers match the server —
        // the un-awaited {flags,stats} partial left every other prop stale, and
        // any surgery divergence stuck until a manual refresh.
        await reloadThenRepaint()
    } catch (e) {
        console.error('saveDistrictEdit:', e)
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
    } finally {
        savingEdit.value = false
    }
}

async function deleteDistrict(districtId) {
    try {
        const resp = await fetch(
            `/api/legislatures/${props.legislature.id}/districts/${districtId}`,
            { method: 'DELETE', headers: { ...csrfHeaders() },
              signal: AbortSignal.timeout(60_000) }
        )
        const data = await resp.json()
        if (!resp.ok) { showStatus('error', t('c_legislature_pages.districts.err_disband', 'Failed to disband district')); return }

        const memberIds    = districtsRef.value.find(d => d.id === districtId)?.members.map(m => m.id) ?? []
        const numUpdates   = data.district_numbers ?? {}
        const colorUpdates = data.color_indices ?? {}

        districtsRef.value = districtsRef.value
            .filter(d => d.id !== districtId)
            .map(d => ({
                ...d,
                ...(numUpdates[d.id]   !== undefined ? { district_number: numUpdates[d.id]   } : {}),
                ...(colorUpdates[d.id] !== undefined ? { color_index:    colorUpdates[d.id] } : {}),
            }))
        childrenRef.value  = childrenRef.value.map(c =>
            memberIds.includes(c.id) ? { ...c, district_id: null, district_seats: null } : c
        )
        if (selectedDistrictId.value === districtId) selectedDistrictId.value = null
        deletingDistrictId.value = null
        // Remove the disbanded district from the label cache and rebuild so
        // its seat-count / name label disappears from the map immediately
        _districtLabelData = _districtLabelData.filter(item => item.distId !== districtId)
        rebuildDistrictLabelGroup()
        restyleAll()
        showStatus('success', t('c_legislature_pages.districts.toast_disbanded', 'District disbanded'))
        // Converge to server truth (2026-08-28 stale-screen fix): the optimistic
        // surgery above gives instant feedback, but only the awaited authoritative
        // reload guarantees the list, counters and layers match the server —
        // the un-awaited {flags,stats} partial left every other prop stale, and
        // any surgery divergence stuck until a manual refresh.
        await reloadThenRepaint()
    } catch (e) {
        console.error('deleteDistrict:', e)
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
    }
}

// Phase 5e — delete one DRAWN district from the leaf list. Same DELETE
// endpoint as Disband, but a drawn district has no member rows to patch
// locally — repaint the revealed layer and partial-reload the data props.
const deletingDrawnId = ref(null)
async function deleteDrawnDistrict(d) {
    if (!d?.id || deletingDrawnId.value) return
    if (!window.confirm(t('c_legislature_pages.districts.confirm_delete_drawn', { name: d.label || d.id }))) return
    deletingDrawnId.value = d.id
    try {
        const resp = await fetch(
            `/api/legislatures/${props.legislature.id}/districts/${d.id}`,
            { method: 'DELETE', headers: { ...csrfHeaders() },
              signal: AbortSignal.timeout(60_000) }
        )
        if (!resp.ok) {
            const err = await resp.json().catch(() => ({}))
            showStatus('error', apiError(resp, err, t('c_legislature_pages.districts.err_delete_district', 'Failed to delete district')))
            return
        }
        showStatus('success', t('c_legislature_pages.districts.toast_drawn_deleted', 'Drawn district deleted'))
        await reloadThenRepaint()   // fresh props FIRST, repaint second (tab-away bug)
    } catch (e) {
        console.error('deleteDrawnDistrict:', e)
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
    } finally {
        deletingDrawnId.value = null
    }
}

// ── Mass tools ────────────────────────────────────────────────────────────────
function openMassTool(type) {
    massToolPanel.value = type
    massToolScope.value = null
}

function closeMassToolPanel() {
    massToolPanel.value = null
    massToolScope.value = null
}

function runMassTool() {
    const scope = massToolScope.value
    if (!scope || massToolRunning.value) return
    if (massToolPanel.value === 'reseed') runMassReseed(scope)
    else runMassDisband(scope)
}

// overrideScopeId — wizard passes null to use current props.scope.id
// silent — when true (wizard path) suppresses mass-job polling + navigation,
//           and does a partial reload instead of a full router.visit()
// Poll /mass-status until the Horizon job for this legislature is no longer
// running. Resolves once `data.running === false`. Used by the silent
// (auto-stepper) path of runMassReseed which can't rely on the interval-driven
// polling that the manual path uses (the manual polling triggers a full
// router.visit when it finishes; the wizard wants to remain on-scope and do
// a partial reload instead). Updates `massProgress` while polling so the
// banner shows live phase updates.
async function waitForMassJob({ pollMs = 2500 } = {}) {
    while (true) {
        try {
            // Per-poll timeout: a hung status fetch would wedge this awaited
            // loop (and the wizard's busy chip) forever — time out and let the
            // catch below fall through to the next poll instead.
            const res  = await fetch(`/api/legislatures/${props.legislature.id}/mass-status`,
                { signal: AbortSignal.timeout(15_000) })
            const data = await res.json()
            if (data.mass_progress) massProgress.value = data.mass_progress
            if (!data.running) {
                massProgress.value = null
                return
            }
        } catch (_) { /* transient network hiccup — keep polling */ }
        await new Promise(r => setTimeout(r, pollMs))
    }
}

async function runMassReseed(scope, overrideScopeId = null, silent = false) {
    closeMassToolPanel()
    massToolRunning.value = true
    if (!silent) {
        massJobRunning.value = true
        startMassStatusPolling()
    }
    try {
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/mass-reseed`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body:    JSON.stringify({
                operation_scope: scope,
                scope_id: overrideScopeId ?? props.scope.id,
                map_id:   props.active_map?.id ?? null,
                // Mixed autoseed: leaf giants in the sweep line-split with the
                // SAME template the panel picker shows — the on-screen choice
                // and the sweep never diverge. (The picker itself defaults to
                // the constitutional Setup Option.)
                template: autoseedTemplate.value,
            }),
            signal:  AbortSignal.timeout(60_000),
        })
        const data = await resp.json()
        if (!resp.ok) {
            if (resp.status === 409) {
                // A mass flag (possibly a ghost) blocks every dispatch —
                // letting the wizard march on would just skip scope after
                // scope silently. Stop the march, show the mass banner so the
                // Halt button is available (Halt clears a ghost immediately),
                // and hand control back to the operator.
                wizardAutoStep.value = false
                wizardAutoSeed.value = false
                clearAutoStepTimer()
                massJobRunning.value = true
                startMassStatusPolling()
                showStatus('error', t('c_legislature_pages.districts.toast_mass_running', { detail: data.error ?? t('c_legislature_pages.districts.mass_running', 'A mass operation is already running.') }))
                return
            }
            showStatus('error', data.error ?? t('c_legislature_pages.districts.err_reseed', 'Reseed failed')); return
        }
        // The endpoint dispatches a Horizon job and returns 202 immediately —
        // `data.districts_created` doesn't exist on the response. We learn the
        // actual count after the job completes (via mass-status polling).
        if (!silent) {
            // Manual path: startMassStatusPolling()'s interval drives the
            // full-page router.visit() once data.running flips to false.
            return
        }
        // Wizard path: wait for the job to actually finish before reloading.
        // Without this wait, router.reload() fires before any districts have
        // been created and the sidebar/map show stale data until the operator
        // manually refreshes. Partial-reload the data props so we stay on
        // scope (manual path navigates; we don't want that for the stepper).
        await waitForMassJob()
        await new Promise(resolve => {
            router.reload({
                only:     ['districts', 'children', 'flags', 'stats'],
                onFinish: resolve,
            })
        })
        showStatus('success', t('c_legislature_pages.districts.toast_autoseed_complete', 'Auto-seed complete'))
    } catch (e) {
        console.error('massReseed:', e)
        // Timeout ≠ failure: the job may still have been dispatched — the
        // mass-status poller (manual path) keeps tracking and reloads honestly.
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
    } finally {
        massToolRunning.value = false
    }
}

async function runMassDisband(scope) {
    closeMassToolPanel()
    massToolRunning.value = true
    massJobRunning.value  = true
    startMassStatusPolling()
    try {
        const resp = await fetch(`/api/legislatures/${props.legislature.id}/mass-disband`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
            body:    JSON.stringify({ operation_scope: scope, scope_id: props.scope.id, map_id: props.active_map?.id ?? null }),
            signal:  AbortSignal.timeout(60_000),
        })
        const data = await resp.json()
        if (!resp.ok) { showStatus('error', data.error ?? t('c_legislature_pages.districts.err_clear', 'Clear failed')); return }
        showStatus('success', t('c_legislature_pages.districts.toast_clear', { deleted: data.districts_deleted, count: data.districts_deleted, scopes: data.scopes_processed }))
        // Stop polling before navigating — prevents double router.visit()
        clearInterval(massStatusTimer)
        massStatusTimer = null
        massJobRunning.value = false
        router.visit(mapUrl(props.scope.id))
    } catch (e) {
        console.error('massDisband:', e)
        // Timeout ≠ failure: the clear may still have landed — the mass-status
        // poller keeps running and reloads to the honest current state.
        showStatus('error', e?.name === 'TimeoutError'
            ? t('c_legislature_pages.districts.timed_out', 'Timed out — the server may be busy; refresh to see the current state.')
            : t('c_legislature_pages.districts.net_error', 'Network error'))
    } finally {
        massToolRunning.value = false
    }
}


// ── XHR-based fetch helper with accurate gzip-aware progress ─────────────────
// fetch()+ReadableStream reports decompressed byte counts but Content-Length is
// the compressed size, so progress immediately overshoots 100%.  XHR's onprogress
// reports *network* bytes (compressed), matching Content-Length exactly.
// onBytes(received, total) — total is 0 when Content-Length is absent.
// timeout=0 means no limit in the browser. That is the rule for every map layer: a browser that
// stops first leaves the server at work and then starts a second heavy read. The server ends a
// layer that takes too long (config cga.page_abort).
function fetchJsonXhr(url, onBytes, timeout = 0) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest()
        xhr.open('GET', url)
        xhr.responseType = 'text'
        xhr.onprogress = (e) => onBytes(e.loaded, e.lengthComputable ? e.total : 0)
        xhr.onload = () => {
            if (xhr.status >= 200 && xhr.status < 300) {
                try { resolve(JSON.parse(xhr.responseText)) }
                catch (e) { reject(e) }
            } else {
                reject(new Error(`HTTP ${xhr.status}`))
            }
        }
        xhr.onerror   = () => reject(new Error(t('c_legislature_pages.districts.net_error', 'Network error')))
        xhr.timeout   = timeout
        xhr.ontimeout = () => reject(new Error(t('c_pagewords.request_timeout', 'Timeout')))
        xhr.send()
    })
}

// ── The two place layers, and what happens when one does not load ─────────────
// Child shapes arrive in bounded pages (W-0670); the old one-answer layer is the fallback.
function fetchChildLayer(z, onBytes = () => {}) {
    let done = 0, now = 0
    return fetchShapePages(props.scope.id, z, {
        fetchPage: url => fetchJsonXhr(url, b => { now = done + b; onBytes(now, 0) })
            .then(d => { done = now; return d }),
    }).catch(() => fetchJsonXhr(`/api/jurisdictions/${props.scope.id}/children.geojson?zoom=${z}`, onBytes))
}
function fetchRevealedLayer(z, onBytes = () => {}) {
    return fetchJsonXhr(
        `/api/legislatures/${props.legislature.id}/revealed.geojson?scope=${props.scope.id}&map=${props.active_map?.id ?? ''}&zoom=${z}`,
        onBytes,
    )
}

const layersMissing = ref([])      // 'children' and/or 'revealed': not on the map, the message says so
const layerBusy     = ref(false)   // a missing layer is being read now
let _layerParts = null             // the answers of this scope and map: { z, children, revealed, self }
let _layerTimer = null
let _layerTries = 0

function clearLayerTimer() {
    if (_layerTimer) { clearTimeout(_layerTimer); _layerTimer = null }
}
function noteLayerFailure(name) {
    return e => { console.error(`map layer ${name} did not load:`, e); return null }
}
// A redraw clears the edit, the placed cut and the proposal. It waits until the person has none open.
function personIsEditing() {
    return !!editingDistrictId.value || pendingAdd.value.size > 0 || pendingRemove.value.size > 0
        || savingEdit.value || drawMode.value || !!autoseedPlan.value
}

// Draws what arrived. With nothing new, or while a person edits, the message stays and the next try is set.
async function settleLayers() {
    const parts = _layerParts
    const still = missingLayers(parts)
    const arrived = layersMissing.value.some(name => !still.includes(name))
    if (arrived && !personIsEditing()) {
        await reinitMapLayers({ parts, keepView: !layersMissing.value.includes('children') })
        return
    }
    // An answer that waits for the end of an edit costs no new read, so it never runs out of tries.
    const delay = layerRetryDelay(still.length === 0 ? 0 : _layerTries)
    clearLayerTimer()
    if (delay !== null) _layerTimer = setTimeout(retryMissingLayers, delay)
}

// Reads each missing layer again: by the timer, and by the Try again button. One read at a time.
async function retryMissingLayers() {
    if (layerBusy.value || !_layerParts || layersMissing.value.length === 0) return
    clearLayerTimer()
    const revision = _reinitRevision
    const parts = _layerParts
    if (missingLayers(parts).length > 0) {
        layerBusy.value = true
        _layerTries++
        if (!parts.children) parts.children = await fetchChildLayer(parts.z).catch(noteLayerFailure('children'))
        if (revision !== _reinitRevision) return   // another scope or map: the new drawing owns the state
        if (!parts.revealed) parts.revealed = await fetchRevealedLayer(parts.z).catch(noteLayerFailure('revealed'))
        if (revision !== _reinitRevision) return
        layerBusy.value = false
    }
    await settleLayers()
}

// ── Map layer init (called on mount AND on every scope change via watch) ───────
// `parts` are layers already read for this same scope and map (a retry): they are drawn, not read again.
async function reinitMapLayers({ parts = null, keepView = false } = {}) {
    if (!_map) return

    // Capture revision immediately — any later reinitMapLayers() call will increment this,
    // letting us detect that our in-flight fetches have been superseded and should be discarded.
    const myRevision = ++_reinitRevision
    clearLayerTimer()
    layerBusy.value = false
    if (!parts) {
        _layerParts = null
        _layerTries = 0
        layersMissing.value = []
    }
    const keptSelection = parts ? selectedDistrictId.value : null

    // 1. Remove all per-scope Leaflet layers, but PRESERVE the basemap and
    //    the WorldPop raster TileLayer — those are mounted once in onMounted
    //    and intentionally outlive scope navigation. Without these guards
    //    the basemap blinks out on every drill-down and the raster toggle
    //    has to be re-clicked.
    _map.eachLayer(layer => {
        if (layer === rasterLayer) return                            // raster TileLayer
        if (layer.options?.pane === 'basemapPane') return            // Protomaps basemap
        _map.removeLayer(layer)
    })

    // 2. Clear layer registry
    for (const k of Object.keys(layerByJid)) delete layerByJid[k]

    // 3. Reset reactive state for the new scope
    brokenGiantIds.value     = new Set()
    selectedDistrictId.value = keptSelection
    editingDistrictId.value  = null
    pendingAdd.value         = new Set()
    pendingRemove.value      = new Set()

    // 4. Clear label group references (toggle refs intentionally NOT reset — user's toggle state
    //    persists across scope changes; rebuildDistrictLabelGroup() returns early while null).
    districtLabelGroup = null
    _districtLabelData = []
    jurisdictionLabelGroup = null

    // 4b. Clear Jurs label marker registry and adjacency map — rebuilt for each scope.
    for (const k of Object.keys(jursLabelMarkers)) delete jursLabelMarkers[k]
    _adjacencyMap = null

    // 4c. Polygon-snap targets are per scope+map — rebuilt below from the fresh
    // fetches. The eachLayer sweep above already removed the marker from the
    // map; drop the stale handle so it can't be re-positioned off-map.
    _snapRings  = []
    _snapMarker = null

    // 5. Sync childrenRef / districtsRef from the latest Inertia props. A retry keeps the rows:
    //    an edit saved since the page load is in them and not in the props.
    if (!parts) {
        childrenRef.value  = props.children.map(c => ({ ...c }))
        districtsRef.value = props.districts.map(districtRowFromProp)
    }

    mapLoading.value   = true
    mapLoadBytes.value = 0
    mapTotalBytes.value = 0

    // 6. Fresh per-scope lookups — O(1) maps used by tooltip closures and label loop
    const childById = {}
    for (const c of childrenRef.value) childById[c.id] = c
    const districtById = {}
    for (const d of districtsRef.value) districtById[d.id] = d

    // Single shared tooltip — prevents multiple tooltips appearing simultaneously
    // (the per-layer bindTooltip + bringToFront() combo causes race conditions)
    const sharedTooltip = L.tooltip({ opacity: 0.92, className: 'leaflet-legislature-tooltip' })

    try {
        // Determine the zoom level the map will settle at after fitBounds().
        // _map.getZoom() is called BEFORE fitBounds() and therefore returns either
        // undefined (first mount) or the previous scope's zoom — both wrong.
        // Instead, predict the post-fitBounds zoom from the scope's bounding box so
        // the simplification tolerance matches what the user actually sees.
        let z
        if (props.scope.bbox) {
            // Clamp to Web Mercator safe range — Leaflet's getBoundsZoom returns Infinity
            // for bounds that touch ±90° (poles are at infinity in EPSG:3857).
            const [south, west, north, east] = props.scope.bbox
            const safeSouth = Math.max(south, -85)
            const safeNorth = Math.min(north,  85)
            const scopeBounds = L.latLngBounds([[safeSouth, west], [safeNorth, east]])
            const predicted = _map.getBoundsZoom(scopeBounds, false)
            z = Number.isFinite(predicted) ? Math.round(predicted) : 6
        } else {
            z = Math.round(_map.getZoom()) || 6
        }

        // Fetch children GeoJSON and revealed sub-districts in parallel,
        // tracking download progress so the loading bar fills in real time.
        let childBytes = 0, childTotal = 0
        let revBytes   = 0, revTotal   = 0
        const updateProgress = () => {
            mapLoadBytes.value  = childBytes + revBytes
            mapTotalBytes.value = (childTotal > 0 && revTotal > 0)
                ? childTotal + revTotal
                : 0   // indeterminate until both Content-Length headers are known
        }

        // A childless leaf giant has no children to fill the map — fetch its OWN
        // boundary so there is a canvas to hand-draw within (else the map is blank
        // and never fits bounds).
        const needSelf = isLeafGiantScope.value
        let revealedWork = null
        if (!parts) {
            revealedWork = fetchRevealedLayer(z, (b, total) => { revBytes = b; revTotal = total; updateProgress() })
                .catch(noteLayerFailure('revealed'))
            const [children, self] = await Promise.all([
                fetchChildLayer(z, (b, total) => { childBytes = b; childTotal = total; updateProgress() })
                    .catch(noteLayerFailure('children')),
                needSelf
                    // A failed fetch kills BOTH the draw canvas and every
                    // polygon-snap target. Fail loudly.
                    ? fetchJsonXhr(`/api/jurisdictions/${props.scope.id}/self.geojson?zoom=${z}`, () => {})
                        .catch(e => { console.error('self.geojson failed — no draw canvas or snap outline:', e); return null })
                    : Promise.resolve(null),
            ])
            // On a slow box the revealed layer takes minutes. The map does not wait that long: past
            // LATE_LAYER_MS it is drawn without the layer, with the message (undefined = still at work).
            const revealed = await Promise.race([
                revealedWork,
                new Promise(resolve => setTimeout(resolve, LATE_LAYER_MS)),
            ])
            parts = { z, children, revealed, self }
        }

        // Guard: if the user navigated to a different scope/map while our fetches were in flight,
        // a newer reinitMapLayers() has already started (and cleared the map). Adding our now-stale
        // layers would create phantom polygons (e.g. GBR 01 from Earth scope appearing on UK scope).
        // JS is single-threaded, so by the time an old Promise.all resolves the newer revision has
        // already been set — simply discard and return.
        if (myRevision !== _reinitRevision) {
            mapLoading.value = false
            return
        }

        _layerParts = parts
        layersMissing.value = missingLayers(parts)
        if (parts.revealed === undefined) {
            // Still at work on the server: take that answer. A second read would only add load.
            layerBusy.value = true
            revealedWork.then(answer => {
                if (myRevision !== _reinitRevision) return
                parts.revealed = answer
                layerBusy.value = false
                settleLayers()
            })
        } else if (layersMissing.value.length > 0) {
            settleLayers()   // nothing new arrived: this sets the next try
        }
        const gj     = parts.children ?? { features: [] }
        const revGj  = parts.revealed ?? { features: [] }
        const selfGj = parts.self

        // Split revealed features: parent_outline features become the non-interactive outline layer;
        // sub_district features become the coloured revealed layer.
        // Must run BEFORE childLayer is built since brokenGiantIds drives getLayerStyle().
        const revColoredFeats = (revGj.features ?? []).filter(f => f.properties?.type !== 'parent_outline')
        const revOutlineFeats  = (revGj.features ?? []).filter(f => f.properties?.type === 'parent_outline')

        if (revColoredFeats.length > 0) {
            brokenGiantIds.value = new Set(
                revColoredFeats.map(f => f.properties.giant_jurisdiction_id ?? f.properties.parent_jurisdiction_id)
            )
        }

        // Phase 5e — polygon-snap targets: the giant's own outline ring(s)
        // plus every live drawn-district ring, held as latlng arrays and
        // projected to container pixels per cursor move. Leaf scope only.
        if (needSelf) {
            for (const f of (selfGj?.features ?? [])) {
                for (const ring of _ringsFromGeometry(f.geometry)) {
                    _snapRings.push(ring.map(c => L.latLng(c[1], c[0])))
                }
            }
            for (const f of revColoredFeats) {
                for (const ring of _ringsFromGeometry(f.geometry)) {
                    _snapRings.push(ring.map(c => L.latLng(c[1], c[0])))
                }
            }
        }

        // Shared per-feature binding — used by the native polygon layer AND
        // each ±360° antimeridian wrap clone, so a hover/click on Russia's
        // Chukotka (or Fiji / NZ) works on whichever copy is under the cursor.
        // Every copy registers under layerByJid[jid] so cross-copy restyle
        // keeps them in sync.
        const bindChildFeature = (feat, layer) => {
                const jid   = feat.id ?? feat.properties?.id
                const child = childById[jid]
                if (!child) return

                registerCopy(jid, layer)

                // Dynamic tooltip content (called on each mouseover/mousemove)
                function tooltipContent() {
                    const c = childById[jid] ?? child
                    const isGiant = isGiantChild(c)
                    const lines = [
                        `<strong>${c.name}</strong>`,
                        t('c_legislature_pages.districts.tip_pop', { n: localeFmt.number(c.population) }),
                        t('c_legislature_pages.districts.tip_fractional', { n: fixedText(c.fractional_seats, 2) }),
                    ]
                    if (isGiant) {
                        lines.push(`<em style="color:#94a3b8">${t('c_legislature_pages.districts.tip_expand', 'Expand in sidebar to see sub-districts')}</em>`)
                    } else if (c.district_seats !== null) {
                        const dist = districtById[c.district_id]
                        lines.push(`${t('c_legislature_pages.districts.tip_district', { seats: c.district_seats })}${dist ? t('c_legislature_pages.districts.tip_members_suffix', { n: dist.members.length }) : ''}`)
                    } else {
                        lines.push(`<em style="color:#fbbf24">${t('c_legislature_pages.districts.tip_unassigned', 'Unassigned — compositable')}</em>`)
                    }
                    // Edit-mode hints
                    if (!isGiant && editingDistrictId.value && editingDistrictId.value !== 'new') {
                        const editDist = districtById[editingDistrictId.value]
                        const isMember = editDist?.members.some(m => m.id === jid)
                        if (isMember) lines.push(`<span style="color:#4ade80">${t('c_legislature_pages.districts.tip_click_remove', 'Click to remove')}</span>`)
                        else if (!c.district_id) lines.push(`<span style="color:#fbbf24">${t('c_legislature_pages.districts.tip_click_add', 'Click to add')}</span>`)
                    } else if (!isGiant && editingDistrictId.value === 'new' && !c.district_id) {
                        lines.push(`<span style="color:#fbbf24">${t('c_legislature_pages.districts.tip_click_select', 'Click to select')}</span>`)
                    }
                    return lines.join('<br>')
                }

                // Tooltip: use shared instance so only one can ever be visible at a time
                layer.on('mouseover', function (e) {
                    sharedTooltip.setContent(tooltipContent())
                    sharedTooltip.setLatLng(e.latlng)
                    sharedTooltip.addTo(_map)
                    const style = getLayerStyle(jid)
                    const hov = {
                        ...style,
                        fillOpacity: Math.min((style.fillOpacity ?? 0.33) + 0.15, 0.9),
                        weight: Math.max((style.weight ?? 1) + 1, 2),
                    }
                    // Restyle every copy (native + antimeridian wraps) so the
                    // whole jurisdiction lights up regardless of which side of
                    // the dateline the cursor is on.
                    //
                    // Do NOT bringToFront() here. With the interactive wrap
                    // clones each L.geoJSON layer owns its own <g>; reordering a
                    // path to the front on hover changes which element is topmost
                    // at the cursor, so mousedown lands on one element (<g>) and
                    // mouseup on another (<path>) — different targets, so the
                    // browser never synthesizes a click. That silently broke
                    // click-to-draw and click-to-select on the map. Districts
                    // read fine without front-ordering (borders share colour).
                    for (const l of copiesOf(jid)) l.setStyle(hov)
                })
                layer.on('mousemove', function (e) {
                    sharedTooltip.setLatLng(e.latlng)
                    sharedTooltip.setContent(tooltipContent())
                })
                layer.on('mouseout', function () {
                    sharedTooltip.remove()
                    restyleLayer(jid)   // resets every copy
                })

                layer.on('click', function (e) {
                    L.DomEvent.stop(e)  // prevent map background _map.on('click') from also firing
                    const c = childrenRef.value.find(x => x.id === jid) ?? child
                    const isGiant = isGiantChild(c)

                    // Edit existing district — click member to remove, click other to add/steal
                    if (editingDistrictId.value && editingDistrictId.value !== 'new') {
                        if (isGiant) return  // can't add giants to a district
                        const editDist = districtsRef.value.find(d => d.id === editingDistrictId.value)
                        const isMember = editDist?.members.some(m => m.id === jid)
                        if (isMember) togglePendingRemove(jid)
                        else          togglePendingAdd(jid)   // steal from other district or add unassigned
                        return
                    }

                    // New district mode — allow clicking unassigned OR stealable polygons
                    if (editingDistrictId.value === 'new') {
                        if (!isGiant) {
                            togglePendingAdd(jid)
                            // Scroll sidebar to show Create button (only if still in draw mode
                            // — fix 7 may have just cancelled if we removed the last member)
                            if (editingDistrictId.value === 'new' && pendingAdd.value.size > 0) {
                                scrollToUnassignedSection()
                            }
                        }
                        return
                    }

                    // Browse mode. Every giant is drillable: a child-bearing giant
                    // drills to compose its children; a CHILDLESS leaf giant drills
                    // to the hand-draw scope (which renders the giant's own boundary).
                    if (isGiant) {
                        drillTo(jid)
                    } else if (c.district_id) {
                        toggleSelectDistrict(c.district_id, /* fromMap */ true)
                    } else {
                        // Click unassigned compositable polygon → auto-start new district.
                        // Guard: if cancel was just fired (within CANCEL_DEBOUNCE_MS), skip
                        // to prevent the ✕ click from immediately re-entering draw mode.
                        if (Date.now() - _lastCancelTime < CANCEL_DEBOUNCE_MS) return
                        startNewDistrict()
                        togglePendingAdd(jid)
                        scrollToUnassignedSection()
                    }
                })
        }

        const childLayer = L.geoJSON(gj, {
            style: feat => getLayerStyle(feat.id ?? feat.properties?.id),
            onEachFeature: bindChildFeature,
            renderer: _shapeCanvas ?? undefined,
        }).addTo(_map)

        // ±360° wrap clones so the at-scope polygons appear continuously when
        // the operator scrolls east/west past the antimeridian — INTERACTIVE
        // (same bindChildFeature) so the wrapped copy hovers/clicks just like
        // the native one and registers under layerByJid for cross-copy restyle.
        addAntimeridianWraps(gj, feat => getLayerStyle(feat.id ?? feat.properties?.id), bindChildFeature)

        if (keepView) {
            // A retry added the revealed layer only: the map stays where the person moved it.
        } else if (gj.features.length > 0) {
            _map.fitBounds(openingBounds(childLayer.getBounds()) ?? childLayer.getBounds(), { padding: [10, 10] })
        } else if (selfGj && (selfGj.features?.length ?? 0) > 0) {
            // Leaf giant — render its OWN boundary as the drawing canvas (faint,
            // non-interactive so map clicks and the draw tool pass through) and fit
            // to it so the basemap + raster center on the giant.
            const giantOutline = L.geoJSON(selfGj, {
                interactive: false,
                style: { color: '#fbbf24', weight: 2, fill: false, dashArray: '4 3' },
                renderer: _shapeCanvas ?? undefined,
            }).addTo(_map)
            const gb = giantOutline.getBounds()
            if (gb.isValid()) _map.fitBounds(gb, { padding: [40, 40] })
        } else if (props.scope.bbox) {
            // Last resort: fit to the scope bbox so the map is never blank.
            const [s, w, n, e] = props.scope.bbox
            _map.fitBounds(L.latLngBounds([[Math.max(s, -85), w], [Math.min(n, 85), e]]), { padding: [40, 40] })
        }

        // ── District label layers (combined badge per district, toggled via buttons) ──
        districtLabelGroup     = L.layerGroup()
        jurisdictionLabelGroup = L.layerGroup()

        // Pre-build district → member layers map (O(C)).
        // Moved before the Jurs loop so districtCenterMap is available for collision detection.
        // Center priority:
        //  1. PostGIS ST_PointOnSurface centroid (dist.centroid) — guaranteed inside polygon.
        //  2. Validation: reject centroid if outside every member polygon bbox (antimeridian guard).
        //  3. Fall back to bbox center of the largest individual member polygon.
        const districtLayerMap = new Map()  // district_id → [{ layer, bounds }]
        childLayer.eachLayer(layer => {
            const jid = layer.feature?.id ?? layer.feature?.properties?.id
            const c = childById[jid]
            if (!c || !c.district_id) return
            let bounds = null
            try { bounds = layer.getBounds() } catch (_) {}
            if (!districtLayerMap.has(c.district_id)) districtLayerMap.set(c.district_id, [])
            districtLayerMap.get(c.district_id).push({ layer, bounds })
        })

        // Pre-compute validated center for every district (O(D)).
        // Used for: (a) Jurs label collision detection, (b) building _districtLabelData.
        const districtCenterMap = new Map()  // district_id → LatLng
        for (const dist of districtsRef.value) {
            const memberLayers = districtLayerMap.get(dist.id) ?? []
            let center = undefined
            if (dist.centroid) {
                const proposed = L.latLng(dist.centroid.lat, dist.centroid.lng)
                let valid = false
                for (const { bounds: b } of memberLayers) {
                    if (valid || !b) continue
                    try {
                        const sw = b.getSouthWest(), ne = b.getNorthEast()
                        if (ne.lng - sw.lng > 180) continue
                        if (b.contains(proposed)) valid = true
                    } catch (_) {}
                }
                if (valid) center = proposed
            }
            if (!center) {
                let best = null, bestArea = -1
                for (const { bounds: b } of memberLayers) {
                    if (!b) continue
                    try {
                        const sw = b.getSouthWest(), ne = b.getNorthEast()
                        const lngSpan = ne.lng - sw.lng
                        if (lngSpan > 180) continue
                        const area = (ne.lat - sw.lat) * lngSpan
                        if (area > bestArea) { bestArea = area; best = b }
                    } catch (_) {}
                }
                if (best) center = best.getCenter()
            }
            if (center) districtCenterMap.set(dist.id, center)
        }

        // Jurisdiction name labels: one per child polygon.
        // If the polygon center is within 0.2° of a district label badge, offset the
        // jurisdiction label upward by 30% of the polygon's latitude span rather than
        // suppressing it — both labels then appear without stacking on the same point.
        const JURS_COLLIDE = 0.2
        for (const child of childrenRef.value) {
            const layer = nativeLayer(child.id)
            if (!layer) continue
            let center = null
            try {
                const b  = layer.getBounds()
                const sw = b.getSouthWest(), ne = b.getNorthEast()
                if (ne.lng - sw.lng <= 180) center = b.getCenter()
            } catch (_) {}
            // On the land of the largest part. The box of a place on both sides of the date line (United States,
            // Russia) goes around the world, and its middle is no place for a name.
            const spot = !center || !hasEditors.value ? nameSpot(layer.feature?.geometry) : null
            if (spot) center = L.latLng(spot[0], spot[1])
            if (!center) continue
            let collides = false
            for (const dc of districtCenterMap.values()) {
                if (Math.abs(dc.lat - center.lat) < JURS_COLLIDE &&
                    Math.abs(dc.lng - center.lng) < JURS_COLLIDE) { collides = true; break }
            }
            if (collides) {
                // Offset upward just enough so the jurisdiction label clears the district badge
                // without moving too far from the polygon center.
                try {
                    const b      = layer.getBounds()
                    const latOff = (b.getNorth() - b.getSouth()) * 0.20
                    center       = L.latLng(center.lat + latOff, center.lng)
                } catch (_) {}
            }
            const jursIcon = L.divIcon({
                className:  '',
                html:       buildJursLabelHtml(child),
                iconSize:   null,
                iconAnchor: [0, 0],
            })
            // Store ALL wrap copies so refreshJursLabels() updates every one.
            jursLabelMarkers[child.id] = addLabelWraps(jurisdictionLabelGroup, center, jursIcon)
        }

        // Build _districtLabelData for regular districts.
        // rebuildDistrictLabelGroup() renders combined badges from this cache on each toggle.
        _districtLabelData = []
        for (const dist of districtsRef.value) {
            const center = districtCenterMap.get(dist.id)
            if (!center) continue
            const color     = districtFillColor(dist.color_index)
            const totalPop  = dist.members.reduce((s, m) => s + m.population, 0)
            const totalFrac = dist.members.reduce((s, m) => s + m.fractional_seats, 0)
            const dev = dist.seats > 0 ? (totalFrac / dist.seats - 1) * 100 : null
            _districtLabelData.push({
                distId: dist.id, center, name: dist.name, seats: dist.seats,
                popStr: formatPop(totalPop), fracStr: fixedText(totalFrac, 2), color,
                chr:          dist.convex_hull_ratio != null ? dist.convex_hull_ratio : null,
                isContiguous: dist.is_contiguous    != null ? dist.is_contiguous    : null,
                hasIntegrity: dist.has_integrity    != null ? dist.has_integrity    : null,
                dev,
            })
        }

        // Revealed sub-district layer: individual jurisdiction polygons for broken-down giants.
        // Each jurisdiction is one GeoJSON feature coloured by its district's color_index.
        // Stroke colour matches fill colour → same-district shared borders are invisible;
        // cross-district borders are visible via colour contrast at the same weight (1) as
        // surrounding country polygons — no artificial boldness.
        if (revColoredFeats.length > 0) {
            // district_id → [{layer, feat}] — populated during onEachFeature so that
            // mouseover can highlight ALL jurisdictions in the same district at once.
            const districtLayerMap = new Map()
            _readOnlyDistrictLayers = districtLayerMap

            // fillOpacity 0.33 = ~67% transparent so the Protomaps basemap and
            // the optional WorldPop raster show through underneath. Border
            // opacity stays 1.0 so districts remain crisply outlined. Hover
            // bumps fill to 0.55 for visual feedback.
            const revStyleFn = feat => {
                const color = DISTRICT_COLORS[feat.properties.color_index ?? 0]
                return { fillColor: color, fillOpacity: 0.33, color, weight: 1, opacity: 1 }
            }
            // Shared binding for the native layer AND its ±360° wrap clones; all
            // copies register into the same districtLayerMap so cross-member
            // highlight (and hover/click) spans the antimeridian.
            const bindRevealedFeature = (feat, layer) => {
                    // Register this layer under its district so siblings can be found later
                    const distId = feat.properties.district_id
                    if (!districtLayerMap.has(distId)) districtLayerMap.set(distId, [])
                    districtLayerMap.get(distId).push({ layer, feat })

                    layer.on('mouseover', e => {
                        sharedTooltip.setContent(
                            `<strong>${feat.properties.parent_name}</strong><br>` +
                            t('c_legislature_pages.districts.tip_sub_district', { n: feat.properties.seats })
                        )
                        sharedTooltip.setLatLng(e.latlng).addTo(_map)
                        // Highlight every jurisdiction belonging to this district together
                        const siblings = districtLayerMap.get(distId) ?? []
                        siblings.forEach(({ layer: l, feat: f }) => {
                            const c = DISTRICT_COLORS[f.properties.color_index ?? 0]
                            l.setStyle({ fillColor: c, fillOpacity: 0.55, color: c, weight: 2, opacity: 1 })
                        })
                    })
                    layer.on('mousemove', e => sharedTooltip.setLatLng(e.latlng))
                    layer.on('mouseout', () => {
                        sharedTooltip.remove()
                        // Restore every jurisdiction in this district back to default
                        const siblings = districtLayerMap.get(distId) ?? []
                        siblings.forEach(({ layer: l, feat: f }) => {
                            const c = DISTRICT_COLORS[f.properties.color_index ?? 0]
                            l.setStyle({ fillColor: c, fillOpacity: 0.33, color: c, weight: 1, opacity: 1 })
                        })
                    })
                    // Click drills into the parent giant jurisdiction (skip in edit/new-district mode)
                    layer.on('click', () => {
                        if (editingDistrictId.value) return  // don't interrupt edit / new-district mode
                        if (drawMode.value) return  // a split tap over a committed piece places a point, never drills
                        drillTo(feat.properties.parent_jurisdiction_id)
                    })
            }

            const revealedLayer = L.geoJSON({ type: 'FeatureCollection', features: revColoredFeats }, {
                style:         revStyleFn,
                onEachFeature: bindRevealedFeature,
                renderer:      _shapeCanvas ?? undefined,
            }).addTo(_map)

            // ±360° wrap clones for the revealed sub-district fills so drilled-in
            // views (Russia, Alaska) tile continuously across the antimeridian —
            // INTERACTIVE (same bindRevealedFeature) so the wrapped copy hovers/
            // clicks like the native and joins the district's highlight group.
            addAntimeridianWraps(
                { type: 'FeatureCollection', features: revColoredFeats },
                revStyleFn,
                bindRevealedFeature,
            )

            // Build per-district label data from revealed sub-layers:
            // group bounds, count members, keep one representative feature per district.
            // Also track largestBounds (biggest individual polygon by lat/lng area) so that
            // the label center uses the largest sub-polygon's centroid rather than the combined
            // bounding box center — which can land in the wrong hemisphere when a district
            // spans the antimeridian (e.g. USA districts including Alaska + Pacific territories).
            const revDistMap = new Map()  // district_id → { bounds, feat, memberCount, largestBounds, largestArea }
            revealedLayer.eachLayer(subLayer => {
                const feat = subLayer.feature
                if (!feat) return
                const distId = feat.properties.district_id
                try {
                    const b  = subLayer.getBounds()
                    const sw = b.getSouthWest(), ne = b.getNorthEast()
                    // Polygons whose bounding box spans > 180° of longitude cross the antimeridian
                    // (e.g. Alaska with Aleutians at +173°E mixed with –130°W vertices, or Russia's
                    // Chukotka with vertices on both sides of ±180°). Their getCenter() lands near
                    // 0°E (North Sea). Only track non-crossing polygons for the label position.
                    const lngSpan    = ne.lng - sw.lng   // raw, always ≥ 0 from Leaflet
                    const notCrossing = lngSpan <= 180
                    const area       = notCrossing ? (ne.lat - sw.lat) * lngSpan : -1
                    if (!revDistMap.has(distId)) {
                        revDistMap.set(distId, {
                            bounds:        L.latLngBounds(b.getSouthWest(), b.getNorthEast()),
                            feat,
                            memberCount:   1,
                            largestBounds: notCrossing ? b : null,
                            largestArea:   area,
                        })
                    } else {
                        const e = revDistMap.get(distId)
                        e.bounds.extend(b)
                        e.memberCount++
                        if (notCrossing && area > e.largestArea) {
                            e.largestBounds = b
                            e.largestArea   = area
                        }
                    }
                } catch (_) {}
            })

            // One seats, pop/frac, and name label per revealed district.
            // Use largestBounds (largest non-antimeridian-crossing polygon) for the center;
            // fall back to combined bounds.getCenter() only if every polygon crossed the antimeridian.
            for (const [distId, { bounds, feat, memberCount, largestBounds }] of revDistMap) {
                const center    = (largestBounds ?? bounds).getCenter()
                const seats     = feat.properties.seats
                const color     = DISTRICT_COLORS[feat.properties.color_index ?? 0]
                const distPop    = feat.properties.district_population
                const distFrac   = feat.properties.district_fractional_seats
                // Fallback: derive population from fractional_seats × quota when actual_population = 0
                const displayPop = distPop > 0 ? distPop : (distFrac > 0 ? Math.round(distFrac * props.quota) : 0)

                // Push to _districtLabelData — rebuildDistrictLabelGroup() renders the combined badge
                const distName = feat.properties.district_number != null
                    ? revealedDistrictName(feat, memberCount)
                    : null
                _districtLabelData.push({
                    distId, center,
                    name:    distName,
                    seats,
                    popStr:  displayPop > 0 ? formatPop(displayPop) : '—',
                    fracStr: distFrac > 0 ? fixedText(Number(distFrac), 2) : '—',
                    color,
                    chr:          feat.properties.convex_hull_ratio ?? null,
                    isContiguous: feat.properties.is_contiguous ?? null,
                    hasIntegrity: feat.properties.has_integrity  ?? null,
                    dev:          (seats > 0 && distFrac > 0) ? (distFrac / seats - 1) * 100 : null,
                })
            }
        }

        // Parent outline layer — non-interactive black stroke drawn on top of the revealed
        // sub-district fill. Preserves the outer border of every broken-down giant jurisdiction
        // at any depth (depth-1 country outlines at Earth scope, depth-2 province outlines, etc.).
        if (revOutlineFeats.length > 0) {
            const outlineStyle = feat => {
                const depth = feat.properties.depth ?? 1
                if (depth >= 3) {
                    // Great-grandchildren: fine dots, barely-there guide line
                    return { fill: false, color: '#0f172a', weight: 0.5, opacity: 0.55, dashArray: '2 5' }
                }
                if (depth === 2) {
                    // Grandchildren (e.g. California within USA at Earth scope): dashed, thinner
                    return { fill: false, color: '#0f172a', weight: 0.75, opacity: 0.7, dashArray: '5 5' }
                }
                // depth 1: direct children of scope — solid weight 1, matches STYLE_NORMAL
                return { fill: false, color: '#0f172a', weight: 1, opacity: 1 }
            }
            L.geoJSON({ type: 'FeatureCollection', features: revOutlineFeats }, {
                style: outlineStyle,
                interactive: false,
                renderer: _shapeCanvas ?? undefined,
            }).addTo(_map)

            // ±360° wrap clones for the outline strokes.
            addAntimeridianWraps(
                { type: 'FeatureCollection', features: revOutlineFeats },
                outlineStyle,
            )
        }

        // Apply the user's current toggle state to the freshly-built label groups.
        rebuildDistrictLabelGroup()
        if (showJurisdictionLabels.value && jurisdictionLabelGroup) jurisdictionLabelGroup.addTo(_map)

        // Build bounding-box adjacency map now that all layerByJid entries are populated.
        buildAdjacencyMap()

    } catch (e) {
        console.error('Failed to load GeoJSON:', e)
    } finally {
        mapLoading.value = false
    }
}

// ── Map init ──────────────────────────────────────────────────────────────────
onMounted(async () => {
    // If a mass job was already running when the page loaded, start polling immediately
    if (massJobRunning.value) startMassStatusPolling()

    // Session heartbeat — see sessionHeartbeat()'s comment. 10 min is well
    // inside the 120 min session lifetime even with background-tab timer
    // throttling; the visibility hook covers laptop-sleep wakes immediately.
    _heartbeatTimer = setInterval(sessionHeartbeat, 10 * 60 * 1000)
    document.addEventListener('visibilitychange', _onVisibleHeartbeat)

    // boxZoom is Leaflet's built-in shift+drag-to-zoom; we disable it while our own
    // drag-select mode is active so Shift+drag can be used for "include assigned" instead.
    //
    // Map options mirror Jurisdictions/Show.vue for consistent zoom + scroll behaviour:
    //   - worldCopyJump=true: panning across the antimeridian snaps the view
    //     back to the equivalent point on the original world copy. Combined
    //     with the ±360° polygon clones added in reinitMapLayers(), this
    //     gives infinite east-west scroll with no empty gaps.
    //   - dynamicMinZoom: the floor zoom is computed from container height
    //     so the world fills the viewport vertically. Below that, Leaflet
    //     would show empty grey above/below the world — the longitudinal
    //     wrap can't fix it. 256×2^z = container height → z = log2(h/256).
    //   - maxBounds: lock latitude to Mercator's [-85.05, 85.05] range
    //     (the projection diverges at the poles); leave longitude wide
    //     (±540° = 1.5 world widths each direction) so worldCopyJump's
    //     antimeridian wrap continues to work.
    //   - maxBoundsViscosity=1.0: hard limit, no rubber-band overshoot.
    const mapEl = document.getElementById('legislature-map')
    const dynamicMinZoom = computeMinZoom(mapEl?.clientHeight)
    _map = L.map('legislature-map', {
        ...MAP_STEPS,
        zoomControl:        true,
        worldCopyJump:      true,
        minZoom:            dynamicMinZoom,
        maxBounds:          [[-85.05, -540], [85.05, 540]],
        maxBoundsViscosity: 1.0,
    })
    _shapeCanvas = shapeCanvasRenderer(L)
    // TV remote: OK enters the map, the arrows move it, Back leaves it (lane E1).
    attachMapRemote(_map, mapRemoteWords(t))
    if (!hasEditors.value) attachLabelRoom(_map)
    nameZoomButtons(_map, t)

    // Re-measure the map on any container size change: device rotation, the
    // portrait re-stack, or the short-viewport reflow. Debounced via
    // scheduleMapRefresh; observing the element catches CSS-only flex resizes
    // that window 'resize' would miss. orientationchange is a fallback.
    if (typeof ResizeObserver !== 'undefined') {
        _mapResizeRO = new ResizeObserver(scheduleMapRefresh)
        _mapResizeRO.observe(mapEl)
    }
    window.addEventListener('orientationchange', scheduleMapRefresh)

    // Custom pane for the Protomaps basemap. zIndex=150 puts it below the
    // default tilePane (200, used by the WorldPop raster) and well below
    // overlayPane (400, used by district polygons). Order from bottom to
    // top: basemap → raster → districts. Districts stay clickable on top.
    _map.createPane('basemapPane')
    _map.getPane('basemapPane').style.zIndex = 150

    // Boundary-data attribution + drop Leaflet's default flag emoji. Mirrors
    // the Jurisdictions/Show.vue attribution wiring so both views credit
    // geoBoundaries explicitly (the polygon GeoJSON layer can't attribute
    // itself the way TileLayer + Protomaps can).
    // At the start side: the Map Quality button floats over the other corner.
    _map.attributionControl.setPosition?.('bottomleft')
    _map.attributionControl.setPrefix(
        '<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>'
    )
    _map.attributionControl.addAttribution(
        `${t('c_jurisdictions.show.attr_boundaries', 'Boundaries')} &copy; <a href="https://www.geoboundaries.org/" target="_blank" rel="noopener">geoBoundaries</a>`
    )

    // Protomaps PMTiles basemap. Same fallback chain as Jurisdictions/Show.vue:
    //   1. Dated bundle resolved by /api/maps/latest-pmtiles.
    //   2. Legacy fixed-filename probe at /maps/world.pmtiles.
    //   3. VITE_PROTOMAPS_URL env (e.g. demo bucket).
    //   4. Nothing configured → polygon-only black background.
    // Wrapped in async IIFE so it doesn't block the rest of onMounted; basemap
    // tiles arrive whenever they arrive — the district layer is the priority.
    ;(async () => {
        try {
            const protomaps = await import('protomaps-leaflet')
            const basemaps  = await import('@protomaps/basemaps')
            let pmtilesUrl = null
            // W-0718: the background choice of the operator. Web only: no local layer is built.
            const webOnly = await webBackgroundInsteadOfLocal(_map)

            try {
                const res = await fetch('/api/maps/latest-pmtiles', { credentials: 'same-origin' })
                if (res.ok) {
                    const data = await res.json()
                    if (data?.url) pmtilesUrl = data.url
                }
            } catch (e) { /* fall through to legacy probe */ }

            if (!pmtilesUrl) {
                try {
                    const head = await fetch('/maps/world.pmtiles', { method: 'HEAD' })
                    if (head.ok) pmtilesUrl = '/maps/world.pmtiles'
                } catch (e) { /* ignore */ }
            }

            if (!pmtilesUrl) {
                const remote = import.meta.env?.VITE_PROTOMAPS_URL || ''
                if (remote) pmtilesUrl = remote
            }

            if (webOnly) return
            // The choice of the operator ("both" when none was made): the file on this box,
            // else the map file on the internet, which the browser reads in parts.
            pmtilesUrl = await backgroundFileFor(pmtilesUrl)
            if (!pmtilesUrl) {
                if (await webBackgroundForMissingLocal(_map)) return
                console.info('Protomaps PMTiles not configured for Legislature view — polygon-only basemap.')
                return
            }

            // Bilingual labels: local `name` plus user's browser-language
            // translation on a second line when it differs from local.
            const browserLang = (navigator.language || 'en').split('-')[0].toLowerCase()
            const flavor      = basemaps.namedFlavor('light')
            const baseLabelRules = protomaps.labelRules(flavor, '')

            const labelRules = baseLabelRules.map(rule => {
                if (rule.dataLayer !== 'places') return rule
                const orig = rule.symbolizer
                if (!(orig instanceof protomaps.CenteredTextSymbolizer)) return rule
                const sharedOpts = rule.__textOpts || { fill: '#333', stroke: '#fff', width: 1 }
                const primary = new protomaps.CenteredTextSymbolizer({
                    ...sharedOpts,
                    labelProps: ['name'],
                    lineHeight: 1.5,
                    font:       '500 12px sans-serif',
                })
                const secondary = new protomaps.CenteredTextSymbolizer({
                    ...sharedOpts,
                    labelProps: (z, f) => {
                        const local = f.props.name
                        const trans = f.props['name:' + browserLang]
                        if (!trans || trans === local) return ['__skip__']
                        return ['name:' + browserLang]
                    },
                    font: '400 10px sans-serif',
                })
                return { ...rule, symbolizer: new protomaps.FlexSymbolizer([primary, secondary]) }
            })

            const layer = protomaps.leafletLayer({
                url:        pmtilesUrl,
                paintRules: protomaps.paintRules(flavor),
                labelRules: labelRules,
                lang:       browserLang,
                pane:       'basemapPane',
                attribution: BASEMAP_CREDIT,
            })
            layer.addTo(_map)
            console.info('Protomaps basemap loaded from', pmtilesUrl, '(lang:', browserLang + ')')
        } catch (e) {
            console.warn('Legislature basemap init failed:', e)
        }
    })()

    // Restore raster overlay if the operator had it on from a prior session.
    // applyRasterOverlay() is a no-op until _map exists, which it now does.
    if (showRaster.value) applyRasterOverlay()

    // Clicking ocean/background in new-district mode with nothing selected = implicit cancel
    _map.on('click', function () {
        if (editingDistrictId.value === 'new' && pendingAdd.value.size === 0) {
            cancelEdit()
        }
    })

    // ── Drag / rubber-band select / deselect ─────────────────────────────────
    // Always active in edit mode (no toggle required).
    // Hold Space to temporarily switch to pan mode.
    //
    // Modifiers at mousedown determine the operation for the whole drag gesture:
    //   No modifier  → ADD: queue unassigned jurisdictions into pendingAdd
    //   Shift held   → ADD (all): like above but also include already-assigned ones
    //   Ctrl held    → REMOVE: dequeue from pendingAdd (for unconfirmed staged adds),
    //                  or queue into pendingRemove (for confirmed district members)
    _map.on('mousedown', function (e) {
        if (!rubberBandActive.value) return
        e.originalEvent.preventDefault()
        _map.dragging.disable()
        _dragStart    = _map.latLngToContainerPoint(e.latlng)
        _dragIsRemove = e.originalEvent.ctrlKey || e.originalEvent.metaKey
        if (rubberBandEl.value) {
            const rb = rubberBandEl.value
            // Red border for remove, blue for add
            rb.style.borderColor = _dragIsRemove ? '#f87171' : '#60a5fa'
            rb.style.background  = _dragIsRemove ? 'rgba(248,113,113,0.08)' : 'rgba(96,165,250,0.08)'
            rb.style.left    = _dragStart.x + 'px'
            rb.style.top     = _dragStart.y + 'px'
            rb.style.width   = '0'
            rb.style.height  = '0'
            rb.style.display = 'block'
        }
    })

    _map.on('mousemove', function (e) {
        if (!rubberBandActive.value || !_dragStart) return
        const cur = _map.latLngToContainerPoint(e.latlng)
        if (rubberBandEl.value) {
            const rb = rubberBandEl.value
            rb.style.left   = Math.min(_dragStart.x, cur.x) + 'px'
            rb.style.top    = Math.min(_dragStart.y, cur.y) + 'px'
            rb.style.width  = Math.abs(cur.x - _dragStart.x) + 'px'
            rb.style.height = Math.abs(cur.y - _dragStart.y) + 'px'
        }
    })

    _map.on('mouseup', function (e) {
        if (!rubberBandActive.value || !_dragStart) return
        _map.dragging.enable()
        if (rubberBandEl.value) rubberBandEl.value.style.display = 'none'

        const end        = _map.latLngToContainerPoint(e.latlng)
        const swPx       = L.point(Math.min(_dragStart.x, end.x), Math.max(_dragStart.y, end.y))
        const nePx       = L.point(Math.max(_dragStart.x, end.x), Math.min(_dragStart.y, end.y))
        const sw         = _map.containerPointToLatLng(swPx)
        const ne         = _map.containerPointToLatLng(nePx)
        const selBounds  = L.latLngBounds(sw, ne)
        const shiftHeld  = e.originalEvent.shiftKey
        const isRemove   = _dragIsRemove
        _dragStart       = null
        _dragIsRemove    = false

        const editDist = editingDistrictId.value !== 'new'
            ? districtsRef.value.find(d => d.id === editingDistrictId.value)
            : null

        for (const child of childrenRef.value) {
            // Giants cannot be composited at this scope — skip them entirely.
            // This mirrors the single-click handler's `if (isGiant) return` guard.
            if (isGiantChild(child)) continue

            const layer = nativeLayer(child.id)
            if (!layer) continue
            let center = null
            try { center = layer.getBounds().getCenter() } catch (_) {}
            if (!center || !selBounds.contains(center)) continue

            if (isRemove) {
                if (shiftHeld) {
                    // Shift+Ctrl drag — undo staged removes (mirror of Ctrl undoing adds)
                    if (pendingRemove.value.has(child.id)) togglePendingRemove(child.id)
                } else {
                    // Ctrl drag — stage for removal: un-stage pending adds first,
                    // then queue confirmed district members into pendingRemove
                    if (pendingAdd.value.has(child.id)) {
                        togglePendingAdd(child.id)  // un-stage staged add
                    } else if (editDist?.members.some(m => m.id === child.id)) {
                        if (!pendingRemove.value.has(child.id)) togglePendingRemove(child.id)
                    }
                }
            } else {
                // Add mode: dragging over a pending-remove member un-stages the removal
                // (works regardless of Shift — intuitive undo gesture)
                if (pendingRemove.value.has(child.id)) {
                    togglePendingRemove(child.id)
                    continue
                }
                // Skip already-assigned jurisdictions unless Shift held
                const isAssigned = !!child.district_id
                if (isAssigned && !shiftHeld) continue
                if (!pendingAdd.value.has(child.id)) togglePendingAdd(child.id)
            }
        }
        restyleAll()
    })

    await reinitMapLayers()

    // ── Wizard bootstrap on mount ─────────────────────────────────────────────
    // Stepper is always visible, so wizard steps are always loaded on mount.
    // router.visit() remounts the component, so wizardSteps (transient) must be
    // re-fetched here.  Auto-seed, skip-seeded, and the auto-step timer are
    // guarded by justStepped so they only run after an explicit step navigation.
    await loadWizardSteps()
    const isNewMap = localStorage.getItem(_wizardLs.newmap) === '1'
    if (isNewMap) {
        localStorage.removeItem(_wizardLs.newmap)
        const first = wizardSteps.value[0]
        if (first && first.scope_id !== props.scope.id) {
            _wizardLastDir = 1
            localStorage.setItem(_wizardLs.lastDir, '1')
            drillTo(first.scope_id)
            return
        }
    }
    // Sync index to where we actually landed
    const idx = wizardSteps.value.findIndex(s => s.scope_id === props.scope.id)
    if (idx >= 0) wizardCurrentIndex.value = idx

    // Only run auto-actions when we arrived via an explicit wizard step.
    const justStepped = localStorage.getItem(_wizardLs.justStepped) === '1'
    localStorage.removeItem(_wizardLs.justStepped)   // consume immediately

    if (justStepped) {
        // Exception-proof (2026-07-17): a throw anywhere in the auto-actions
        // (a Leaflet teardown race, an aborted fetch) used to kill the whole
        // bootstrap — no timer, wizard silently dead. Degrade to "stay here,
        // arm the countdown" instead.
        let navigatedAway = false
        try {
            navigatedAway = await runWizardAutoActions()
        } catch (e) {
            console.error('wizard auto-actions:', e)
        }
        if (!navigatedAway && wizardAutoStep.value) {
            startAutoStepTimer()
        }
    } else if (wizardAutoStep.value) {
        // Auto Step is CHECKED (persisted) but we landed here by ordinary
        // navigation — the march must survive any remount, not only
        // stepper-arrow ones. Auto-SEED stays justStepped-gated (no surprise
        // seeding on casual navigation); the countdown just resumes.
        startAutoStepTimer()
    }
})

// Re-initialize map layers when the scope changes within the same mounted instance.
// onMounted handles the initial load; this watch handles subsequent prop-only updates
// (e.g. if Inertia ever delivers a partial update rather than a full remount).
watch(() => props.scope.id, async () => {
    discardAutoseedPlan()   // a proposal is scope-bound — never survives navigation
    if (drawMode.value) exitDrawMode()   // an armed tap / placed cut is scope-bound too
    undoStack.value = []    // undo ids target the previous scope's districts
    await reinitMapLayers()

    // Steps may be empty if this fires before onMounted's bootstrap completes.
    // Load them now if missing.
    if (wizardSteps.value.length === 0) {
        await loadWizardSteps()
    }

    // Sync the current-index to wherever we actually landed
    const idx = wizardSteps.value.findIndex(s => s.scope_id === props.scope.id)
    if (idx >= 0) wizardCurrentIndex.value = idx

    // Delegate to the shared auto-seed + skip-seeded + auto-step logic.
    // This watch fires for prop-only updates (rare — most navigations use
    // router.visit() which remounts and goes through onMounted instead).
    // Apply the same justStepped guard: onMounted didn't run here, so the flag
    // is still in localStorage if this was triggered by a wizard step.
    const justStepped = localStorage.getItem(_wizardLs.justStepped) === '1'
    localStorage.removeItem(_wizardLs.justStepped)

    if (justStepped) {
        // Exception-proof — same posture as the onMounted call site.
        let navigatedAway = false
        try {
            navigatedAway = await runWizardAutoActions()
        } catch (e) {
            console.error('wizard auto-actions:', e)
        }
        if (!navigatedAway && wizardAutoStep.value) {
            startAutoStepTimer()
        }
    } else if (wizardAutoStep.value) {
        startAutoStepTimer()   // the march survives non-stepper navigation
    }
})

// Disable Leaflet's native boxZoom while rubber-band is active so Shift+drag
// works for "include assigned" rather than zooming.
// Also: when rubber-band is suspended (Space held), cancel any in-progress drag
// and re-enable map panning.
watch(rubberBandActive, (active) => {
    if (!_map) return
    if (active) {
        _map.boxZoom.disable()
    } else {
        _map.boxZoom.enable()
        // Cancel mid-rubber-band drag if space was pressed during it
        if (_dragStart) {
            _dragStart = null
            _dragIsRemove = false
            if (rubberBandEl.value) rubberBandEl.value.style.display = 'none'
            _map.dragging.enable()
        }
    }
})

// ── Space-to-pan: hold Space to temporarily suspend rubber-band and pan the map ──
function _onSpaceDown(e) {
    if (e.code !== 'Space' || !editingDistrictId.value || isSpaceHeld.value) return
    // Don't steal Space from inputs / textareas
    if (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target?.tagName)) return
    e.preventDefault()
    isSpaceHeld.value = true
    if (_map) _map.dragging.enable()
}
function _onSpaceUp(e) {
    if (e.code !== 'Space') return
    isSpaceHeld.value = false
    // Dragging is re-disabled automatically by the rubber-band mousedown handler
}

// ── Mobile viewport handling: re-measure the Leaflet container after any size
//    change (rotation, portrait re-stack, short-viewport reflow). Leaflet caches
//    the container size at init and never re-reads it; without invalidateSize()
//    tiles/center go stale after a rotate, and the height-derived minZoom floor
//    (computeMinZoom) becomes wrong for the new height.
let _mapResizeRO = null
let _mapResizeTimer = null
function refreshMapViewport() {
    if (!_map) return
    _map.invalidateSize({ animate: false })
    const h = document.getElementById('legislature-map')?.clientHeight
    if (!h) return
    const newMin = computeMinZoom(h)
    if (newMin !== _map.getMinZoom()) _map.setMinZoom(newMin)
    if (_map.getZoom() < newMin) _map.setZoom(newMin)
}
function scheduleMapRefresh() {
    if (_mapResizeTimer) clearTimeout(_mapResizeTimer)
    // Debounce + rAF: measure once, after the CSS layout settles and paints.
    _mapResizeTimer = setTimeout(() => { _mapResizeTimer = null; requestAnimationFrame(refreshMapViewport) }, 150)
}

window.addEventListener('keydown', _onSpaceDown)
window.addEventListener('keyup',   _onSpaceUp)
window.addEventListener('keydown', _onSplitEscape)
onUnmounted(() => {
    window.removeEventListener('keydown', _onSpaceDown)
    window.removeEventListener('keyup',   _onSpaceUp)
    window.removeEventListener('keydown', _onSplitEscape)
    _drawBarMq?.removeEventListener('change', _onDrawBarMq)
    if (_heartbeatTimer) { clearInterval(_heartbeatTimer); _heartbeatTimer = null }
    document.removeEventListener('visibilitychange', _onVisibleHeartbeat)
    if (_mapResizeRO) { _mapResizeRO.disconnect(); _mapResizeRO = null }
    window.removeEventListener('orientationchange', scheduleMapRefresh)
    if (_mapResizeTimer) { clearTimeout(_mapResizeTimer); _mapResizeTimer = null }
    clearAutoseedOverlay()  // detach proposal layers from the outgoing map instance
    clearAutoStepTimer()   // safety cleanup in case of unexpected unmount mid-countdown
    clearLayerTimer()
    _reinitRevision++      // an answer that arrives after this draws nothing and sets no new try
    // The mass-status + elapsed timers leak across navigation if a job is
    // running when the operator leaves the page. Without this cleanup, every
    // 2.5s the dead component still hits /api/legislatures/{id}/mass-status,
    // burning a PHP-FPM worker per cycle. Multiple historical visits compound.
    if (massStatusTimer) { clearInterval(massStatusTimer); massStatusTimer = null }
    if (elapsedTimer)    { clearInterval(elapsedTimer);    elapsedTimer    = null }
    // statusTimer is the toast auto-dismiss timeout. If the operator triggers
    // a save → toast → navigates away within ~3.5s, the setTimeout callback
    // would otherwise fire on a dead component. Vue 3 is forgiving but it's
    // a latent leak we may as well close.
    if (statusTimer)     { clearTimeout(statusTimer);      statusTimer     = null }
})

// Re-initialize map layers when the active map changes (e.g. switching from Test Map to another).
// Without this, the old map's layers stay visible even though a different map is selected.
watch(() => props.active_map?.id, async () => {
    discardAutoseedPlan()   // proposal targets the previous plan selection
    if (drawMode.value) exitDrawMode()   // a pending cut targets the previous draft
    undoStack.value = []    // undo ids belong to the previous plan's districts
    await reinitMapLayers()
})

// Highlight name labels when a district is selected/deselected.
// Uses data-district-id on the .district-label-name divs to toggle invert style.
watch(selectedDistrictId, (newId, oldId) => {
    if (oldId) {
        document.querySelectorAll(`.district-label-name[data-district-id="${oldId}"]`).forEach(el => {
            el.style.background = ''
            el.style.color      = ''
        })
    }
    if (newId) {
        const d     = districtsRef.value.find(x => x.id === newId)
        const color = districtFillColor(d?.color_index ?? 0)
        document.querySelectorAll(`.district-label-name[data-district-id="${newId}"]`).forEach(el => {
            el.style.background = color
            el.style.color      = '#0f172a'
        })
    }
})

// Refresh Jurs label content whenever the pending set or edit mode changes.
// flush:'post' ensures Vue has finished rendering before we update Leaflet icons.
watch([pendingAdd, editingDistrictId], refreshJursLabels, { flush: 'post' })
</script>

<style>
/* Ocean background — no tile layer needed */
#legislature-map .leaflet-container {
    background: var(--cc-black) !important;
}

/* W-0670: the place shapes draw on a canvas under the drawing tools' SVG layer. The SVG box
   lets pointer events through, so the canvas shapes below still take hover and click; the
   drawing tools' own shapes keep their events. */
#legislature-map .leaflet-overlay-pane > svg {
    pointer-events: none;
}


/* Shared tooltip styling */
.leaflet-legislature-tooltip {
    background: color-mix(in oklch, var(--cc-gray-900) 95%, transparent);
    border: 1px solid var(--cc-gray-700);
    color: var(--cc-gray-200);
    font-size: 12px;
    line-height: 1.5;
    padding: 6px 9px;
    border-radius: 4px;
    pointer-events: none;
    white-space: nowrap;
}
.leaflet-legislature-tooltip::before {
    display: none;
}

/* Fade transition for status toast */
.fade-enter-active, .fade-leave-active { transition: opacity 0.3s ease; }
.fade-enter-from, .fade-leave-to       { opacity: 0; }

/* bg-gray-850 utility (not in default Tailwind) */
.bg-gray-850 { background-color: color-mix(in oklch, var(--cc-gray-800) 50%, var(--cc-gray-900)); }

/* District name/info combined badge — centered on PointOnSurface centroid.
   Content grows with each active toggle: name, then seats, then pop/frac. */
.district-label-name {
    transform: translate(-50%, -50%);    /* center the div on the anchor point */
    background: color-mix(in oklch, var(--cc-gray-900) 88%, transparent);
    color: var(--cc-gray-200);
    border: 2px solid;                   /* color set via inline style */
    border-radius: 4px;
    padding: 3px 8px;
    font-size: 11px;
    font-weight: 700;
    font-family: ui-monospace, monospace;
    white-space: nowrap;
    pointer-events: none;
    box-shadow: 0 1px 5px rgba(0,0,0,0.55);
    letter-spacing: 0.04em;
    transition: background 0.15s, color 0.15s;
}

/* Sub-line stat text inside the combined district badge (seats / pop / frac) */
.district-label-stat {
    display: block;
    font-size: 11px;
    font-weight: 400;
    color: var(--cc-gray-100);
    letter-spacing: 0.02em;
}

/* Jurisdiction name labels — subdued, centered on polygon bounding-box center */
.jurisdiction-name-label {
    transform: translate(-50%, -50%);
    background: color-mix(in oklch, var(--cc-black) 60%, transparent);
    color: var(--cc-gray-200);
    border-radius: 3px;
    padding: 2px 5px;
    font-size: 13px;
    font-weight: 500;
    white-space: nowrap;
    pointer-events: none;
    text-align: center;
    line-height: 1.4;
    text-shadow: 0 1px 3px rgba(0,0,0,0.95);
}
.jurisdiction-pop-label {
    color: var(--cc-gray-400);
    font-size: 12px;
    font-weight: 400;
}
.jurisdiction-rep-label {
    color: #fbbf24;   /* amber-400 — apportionment weight, visually distinct from pop */
    font-size: 12px;
    font-weight: 600;
}

/* Rubber-band drag-select/remove overlay.
   Border color and background are set dynamically in JS:
   blue (#60a5fa) for add, red (#f87171) for remove (Ctrl held). */
.rubber-band {
    position: absolute;
    border: 2px dashed #60a5fa;
    background: rgba(96, 165, 250, 0.08);
    pointer-events: none;
    z-index: 1000;
}

/* ── Split-cut drag handles — 44px invisible hit target around a 14px dot.
   touch-action:none keeps the browser from claiming the drag for scrolling;
   Leaflet's marker Draggable does the rest (its events never reach the map). */
.split-handle {
    background: transparent;
    border: 0;
    cursor: grab;
    touch-action: none;
}
.split-handle-dot {
    position: absolute;
    left: 50%; top: 50%;
    width: 14px; height: 14px;
    margin: -7px 0 0 -7px;
    border-radius: 9999px;
    background: #fbbf24;
    border: 2px solid #7c2d12;
    box-shadow: 0 0 0 2px rgba(15, 23, 42, 0.6);
}
/* Mid-line handle (translates the whole cut) — hollow ring, so the operator
   can tell "move the line" apart from "move an end". */
.split-handle-dot--mid {
    width: 16px; height: 16px;
    margin: -8px 0 0 -8px;
    background: #0f172a;
    border: 3px solid #fbbf24;
}

/* ── Mobile District Mapper — SHORT viewports (phone landscape, any short window).
   The <aside> becomes the single scroll container; the former flex-1 scroll
   regions collapse to natural height so the whole sidebar scrolls as one. The
   two `sticky top-0` headers share one scroll context here, so pin them static
   to avoid overlap. Height-only trigger intentionally also helps a short DESKTOP
   window (same clipping bug). 600px cleanly separates landscape (~360-450px tall)
   from portrait (~700-930px tall, handled below). Desktop tall layout is untouched. */
@media (max-height: 600px) {
    .lm-sidebar       { overflow-y: auto; overflow-x: hidden; -webkit-overflow-scrolling: touch; }
    .lm-sidebar-body,
    .lm-sidebar-list  { flex: 0 0 auto; min-height: 0; overflow: visible; }
    .lm-sidebar-list .sticky { position: static; }
}

/* ── Portrait phones/phablets: STACK map on top, full-width scrolling sidebar
   below. dvh excludes the mobile URL bar (vh fallback first). The ResizeObserver
   re-measures Leaflet when the map height switches from flex-1 to 45dvh. Gated to
   <=768px so desktop/large-tablet portrait windows are unaffected. */
@media (orientation: portrait) and (max-width: 768px) {
    .lm-split    { flex-direction: column; }
    .lm-mapside  { flex: 0 0 45vh; flex: 0 0 45dvh; min-height: 0; }
    .lm-sidebar  { width: 100%; max-width: 100%; flex: 1 1 auto; min-height: 0;
                   overflow-y: auto; overflow-x: hidden; -webkit-overflow-scrolling: touch; }
    .lm-sidebar-body,
    .lm-sidebar-list  { flex: 0 0 auto; min-height: 0; overflow: visible; }
    .lm-sidebar-list .sticky { position: static; }
}

/* ── Read-only layout (phone, tablet, television, car). The editors are not drawn in
   these modes; the map keeps pan and zoom, and a list sits beside or below it. The
   mode comes from the root element's data-device, never from the window size. */
.lm-readonly { display: flex; flex-direction: column; flex: 0 0 22rem; max-inline-size: 42%;
               min-block-size: 0; min-inline-size: 0; overflow: hidden;
               background: var(--gov-surface); border-inline-end: 1px solid var(--gov-border); }
.lm-readonly-head { flex-shrink: 0; padding: var(--space-3) var(--space-4); border-block-end: 1px solid var(--gov-border);
                    display: flex; flex-direction: column; gap: var(--space-2); }
.lm-readonly-kicker { font-size: var(--text-xs); color: var(--gov-fg-muted); }
.lm-readonly-title { margin: 0; font-size: var(--text-lg); font-weight: var(--weight-bold); color: var(--gov-fg); overflow-wrap: anywhere; }
.lm-readonly-trail { display: flex; flex-wrap: wrap; gap: var(--space-1); font-size: var(--text-xs); color: var(--gov-fg-muted); }
.lm-readonly-trail a, .lm-readonly-link { color: var(--gov-link); }
.lm-readonly-here { color: var(--gov-fg-strong); font-weight: var(--weight-medium); }
.lm-readonly-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--space-2); margin: 0; }
.lm-readonly-stats div { background: var(--gov-surface-subtle); border: 1px solid var(--gov-border); border-radius: var(--radius-md); padding: var(--space-2); text-align: center; }
.lm-readonly-stats dt { font-size: var(--text-xs); color: var(--gov-fg-muted); }
.lm-readonly-stats dd { margin: 0; font-size: var(--text-base); font-weight: var(--weight-semibold); color: var(--gov-fg); font-variant-numeric: tabular-nums; }
.lm-readonly-map, .lm-readonly-note { margin: 0; font-size: var(--text-xs); color: var(--gov-fg-muted); }
.lm-readonly-link { font-size: var(--text-sm); min-block-size: var(--target-min); display: inline-flex; align-items: center; }
.lm-readonly-list { flex: 1 1 auto; min-block-size: 0; }
/* Work row W-0931: the list way to move a place between districts. It opens below the list. */
.lm-listedit { flex: 0 1 auto; min-block-size: var(--target-min, 2.75rem); max-block-size: 60%; overflow-y: auto;
               border-block-start: 1px solid var(--gov-border); }
.lm-listedit[open] { flex: 1 1 60%; }
.lm-listedit-open { display: flex; align-items: center; min-block-size: var(--target-min, 2.75rem); padding: 0 var(--space-4);
                    font-weight: var(--weight-semibold, 600); cursor: pointer; }
.lm-listedit-open:focus-visible { outline: 3px solid var(--gov-focus, #1d4ed8); outline-offset: -3px; }
.lm-listedit--dark { border-color: #1f2937; color: #e5e7eb; flex-shrink: 0; }
.lm-listedit--dark .lm-listedit-open:focus-visible { outline-color: #fbbf24; }
[data-device="tv"] .lm-listedit-open { font-size: 1.15rem; min-block-size: 3.5rem; }
/* Work row W-0934: a tablet of 1024 by 600. While the list editor is open it takes the place of the
   read-only list, so the buttons of a move have the whole panel under the head. On a short screen the
   head also gives up its figures and notes. The map keeps its place and its pan and zoom by finger. */
.lm-readonly:has(> .lm-listedit[open]) .lm-readonly-list { display: none; }
.lm-readonly:has(> .lm-listedit[open]) .lm-listedit { flex: 1 1 auto; max-block-size: none; min-block-size: 0; }
@media (max-height: 700px) {
    .lm-readonly:has(> .lm-listedit[open]) .lm-readonly-stats,
    .lm-readonly:has(> .lm-listedit[open]) .lm-readonly-map,
    .lm-readonly:has(> .lm-listedit[open]) .lm-readonly-link,
    .lm-readonly:has(> .lm-listedit[open]) .lm-readonly-note { display: none; }
}
.lm-split--readonly .lm-mapwrap { min-block-size: 0; }
.lm-split--readonly .lm-mapside { flex: 1 1 auto; min-block-size: 0; }

/* Tablet and television: the list stays beside the map. The older portrait rule for a
   narrow window stacks the editor panel; it does not apply to this layout. */
.lm-split.lm-split--readonly { flex-direction: row; }

/* Phone and car: the map on top, the list below it. */
[data-device="phone"] .lm-split--readonly,
[data-device="car"] .lm-split--readonly { flex-direction: column-reverse; }
[data-device="phone"] .lm-split--readonly .lm-mapwrap,
[data-device="car"] .lm-split--readonly .lm-mapwrap { flex: 1 1 55%; }
[data-device="phone"] .lm-split--readonly .lm-readonly,
[data-device="car"] .lm-split--readonly .lm-readonly { flex: 1 1 45%; max-inline-size: 100%; inline-size: 100%;
               border-inline-end: 0; border-block-start: 1px solid var(--gov-border); overflow-y: auto; }
/* Phone: the page grows and scrolls, so the map keeps a height at which its zoom buttons, its layer
   buttons and its credit line do not cover each other. */
[data-device="phone"] .app-shell--flush:has(.lm-split--readonly) { block-size: auto; min-block-size: 100dvh; }
[data-device="phone"] .lm-split--readonly .lm-mapwrap { flex: 1 0 auto; block-size: max(20rem, 50dvh); }
[data-device="phone"] .lm-split--readonly .lm-readonly { flex: 0 0 auto; }
[data-device="phone"] .lm-split--readonly .lm-readonly-list,
[data-device="car"] .lm-split--readonly .lm-readonly-list { flex: 0 0 auto; }
[data-device="phone"] .lm-split--readonly .lm-readonly-note,
[data-device="car"] .lm-split--readonly .lm-readonly-note { display: none; }

/* Television: a wider list with larger type, read from across the room. */
[data-device="tv"] .lm-split--readonly .lm-readonly { flex-basis: 30rem; }
[data-device="tv"] .lm-readonly-title { font-size: var(--text-2xl); }
[data-device="tv"] .lm-readonly-kicker,
[data-device="tv"] .lm-readonly-trail,
[data-device="tv"] .lm-readonly-stats dt,
[data-device="tv"] .lm-readonly-map,
[data-device="tv"] .lm-readonly-note { font-size: var(--text-sm); }
</style>
