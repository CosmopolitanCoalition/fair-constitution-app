/* Lane learn-text (W-0708): Learn text for the pages of the page registry that have no authored
   K-2 entry (registry/education.js). The personal workspace, the settings area, the household,
   the node pages and the device pages.

   One row is one page, named by its id in the page registry (registry/surfaces.js). The text
   lives in the English catalogue resources/js/i18n/locales/en/c_personal.json under lrn_<id>_*,
   with the dashes of the id written as underscores:
     lrn_<id>_learn          what the page is for
     lrn_<id>_s<n>_do        step n: what to do
     lrn_<id>_s<n>_detail    step n: how, in one or two sentences
     lrn_<id>_not            what a person cannot do on the page, and where to go instead
   A row holds:
     controls  for each step, the catalogue key of the button or field label the step names.
               The key is one the page itself uses. tests/js/learnCoverage.test.mjs checks that
               the page uses the key and that the step text holds its English words.
     go        the pages to go to instead, by registry id
     guide     the slug of the assistant set-up guide for this page (lib/assistantSetup.js), if any

   The Learn drawer (Components/ShellV2/LearnFlyout.vue) shows the authored K-2 entry of the
   page's surface first. When there is none, it finds the page row by the address and shows the
   row here. scripts/learn/learn_coverage.mjs lists every page and whether it has Learn text. */

/** The Learn text rows, by page id. */
export const PAGE_LEARN = {
    /* Lane F1 (the one frame): the space homes, the setup checklist and Accounts and keys. */
    'space-household': { controls: ['c_frame.hh_people', 'c_frame.hh_rooms'], go: ['household', 'workspace-devices'] },
    'space-organizations': { controls: ['c_frame.org_find', 'c_frame.org_mine'], go: ['org-registry'] },
    'space-community': { controls: ['c_frame.civ_places', 'c_frame.civ_offices'], go: ['jurisdiction-browser', 'elections'] },
    'space-box': { controls: ['c_frame.pg_box_setup', 'c_frame.box_linked'], go: ['space-box-setup', 'settings-boxes'] },
    'space-box-setup': { controls: ['c_setupcard.card_continue', 'c_frame.setup_all'], go: ['space-box', 'settings-home'] },
    'accounts-keys': { controls: ['c_frame.keys_filter', 'c_frame.keys_add'], go: ['workspace-services', 'workspace-security'] },
    'workspace-home': { controls: ['c_personal.home_now', 'c_personal.ohm_tiles', 'c_personal.ohm_community_more'], go: ['workspace-calendar', 'workspace-tasks'] },
    'workspace-voice': { controls: ['c_personal.voice_short', 'c_personal.voice_read', 'c_personal.say_title'], go: ['workspace-jarvis'] },
    'workspace-calendar': { controls: ['c_personal.cal_add', 'c_personal.ws_next', 'c_personal.cal_avail_add'], go: ['workspace-services'] },
    'workspace-tasks': { controls: ['c_personal.tasks_save', 'c_personal.tasks_show', 'c_personal.tasks_project_add'], go: ['workspace-timers', 'workspace-routines'] },
    'workspace-task-lists': { controls: ['c_worklist.make_do', 'c_worklist.numbered', 'c_worklist.import'], go: ['workspace-tasks', 'workspace-task-import'] },
    'workspace-task-import': { controls: ['c_worklist.imp_check', 'c_worklist.imp_result', 'c_worklist.imp_write'], go: ['workspace-task-lists'] },
    'workspace-contacts': { controls: ['c_personal.crm_save', 'c_personal.crm_search_go', 'c_personal.crm_followup_add'], go: ['workspace-messages'] },
    'workspace-pipelines': { controls: ['c_personal.pl_show', 'c_personal.svc_refresh', 'c_personal.plr_goto'], go: ['workspace-routines'] },
    'workspace-devices': { controls: ['c_personal.dev_on', 'c_personal.dev_vol_up', 'c_personal.svc_goto'], go: ['workspace-services'] },
    'workspace-texts': { controls: ['c_personal.tx_new', 'c_personal.tx_reply', 'c_personal.notes_search'], go: ['workspace-services', 'workspace-messages'] },
    'workspace-messages': { controls: ['c_personal.dmx_start', 'c_personal.dmx_group_make', 'c_personal.dmx_list'], go: ['workspace-contacts', 'outside'] },
    'workspace-phone': { controls: ['c_personal.ph_call', 'c_personal.ph_answer', 'c_personal.ph_hangup'], go: ['workspace-services', 'outside'] },
    'workspace-media': { controls: ['c_personal.md_up', 'c_personal.mdt_open', 'c_personal.svc_goto'], go: ['workspace-music', 'workspace-media-details'] },
    'workspace-music': { controls: ['c_personal.mus_search_go', 'c_personal.mus_make_list', 'c_personal.mus_where'], go: ['settings-sound'] },
    'workspace-timers': { controls: ['c_personal.tmr_start', 'c_personal.tmr_set_alarm', 'c_personal.tmr_show_room'], go: ['workspace-calendar'] },
    'workspace-signatures': { controls: ['c_personal.sgn_start', 'c_personal.sgn_sign', 'c_personal.sgn_confirm'], go: ['agreements'] },
    'workspace-workouts': { controls: ['c_personal.wkm_new_program', 'c_personal.wkm_start_free', 'c_personal.wkt_open_mode'], go: ['workspace-workout-mode'] },
    'workspace-workout-mode': { controls: ['c_personal.wkt_set_done', 'c_personal.wkt_next', 'c_personal.wkt_end'], go: ['workspace-workouts'] },
    'workspace-content': { controls: ['c_personal.mwk_make', 'c_personal.mwk_show_archived', 'c_personal.cbd_open_board'], go: ['workspace-content-board'] },
    'workspace-content-glossary': { controls: ['c_personal.ttr_glossary_owner', 'c_personal.ttr_term_save', 'c_personal.ttr_term_remove'], go: ['workspace-content'] },
    'workspace-content-board': { controls: ['c_personal.cbd_owner', 'c_personal.cbd_all_projects', 'c_personal.cbd_job_failed'], go: ['workspace-content'] },
    'workspace-posts': { controls: ['c_personal.opq_save_new', 'c_personal.opq_check', 'c_personal.opq_approve'], go: ['workspace-connections'] },
    'workspace-post-archive': { controls: ['c_outsocial.up_send', 'c_outsocial.po_see', 'c_outsocial.rp_title'], go: ['workspace-posts', 'workspace-post-figures'] },
    'workspace-ads': { controls: ['c_outsocial.ad_new', 'c_outsocial.ad_make', 'c_outsocial.ad_start'], go: ['workspace-post-figures', 'workspace-services'] },
    'workspace-post-figures': { controls: ['c_outsocial.fig_read', 'c_outsocial.promote'], go: ['workspace-posts', 'workspace-ads'] },
    'settings-open-profile': { controls: ['c_outsocial.op_start', 'c_outsocial.op_copy', 'c_outsocial.op_accept'], go: ['posts', 'settings-audience'] },
    'workspace-media-details': { controls: ['c_personal.mdt_start', 'c_personal.mdt_wrong', 'c_personal.mdt_add_key'], go: ['workspace-media', 'workspace-services'] },
    'workspace-jarvis': { controls: ['c_assistants.send', 'c_assistants.new', 'c_assistants.panel_open'], go: ['settings-tools', 'workspace-questions'] },
    'workspace-questions': { controls: ['c_personal.q_send', 'c_personal.q_defer', 'c_personal.q_save'], go: ['workspace-jarvis', 'workspace-notes'] },
    'workspace-notes': { controls: ['c_personal.notes_save', 'c_personal.notes_pin', 'c_personal.lck_lock_note'], go: ['settings-locked-area'] },
    'workspace-labels': { controls: ['c_personal.lbl_save', 'c_personal.lbl_change', 'c_personal.lbl_restore'], go: ['workspace-notes', 'workspace-tasks'] },
    'workspace-inbox': { controls: ['c_personal.mail_only_unread', 'c_personal.mail_save_draft', 'c_personal.mail_ask'], go: ['workspace-labels'] },
    'workspace-receptionist': { controls: ['c_personal.rcp_on', 'c_personal.rcp_add', 'c_personal.rcp_notice'], go: ['workspace-calendar', 'workspace-connections'] },
    'workspace-dashboards': { controls: ['c_frame.open'], go: ['workspace-calendar', 'workspace-tasks', 'workspace-routines'] },
    'workspace-routines': { controls: ['c_personal.vrt_save', 'c_personal.vrt_run', 'c_personal.rtn_approve'], go: ['settings-tools'] },
    'workspace-routine-editor': { controls: ['c_personal.wfe_add_step', 'c_personal.wfe_test_run', 'c_personal.wfe_save'], go: ['workspace-routines', 'settings-tools'] },
    'workspace-screen-pictures': { controls: ['c_personal.shr_page_download', 'c_personal.shr_page_delete'], go: ['workspace-jarvis'] },
    'posts': { controls: ['c_personal.cpo_post', 'c_personal.cpo_feed', 'c_personal.cpo_take_down'], go: ['settings-audience'] },
    'outside': { controls: ['c_personal.olc_hold', 'c_personal.olc_send', 'c_personal.olc_channels'], go: ['workspace-connections', 'workspace-contacts'] },
    'share-in': { controls: ['c_personal.phn_share_note_button', 'c_personal.phn_share_message_send'], go: ['workspace-messages', 'workspace-notes'] },
    'settings-home': { controls: ['c_personal.set_title'], go: ['settings-audience', 'household'] },
    'household': { controls: ['c_personal.hh_send_invite', 'c_personal.hro_link_make', 'c_personal.hh_add'], go: ['residency', 'settings-audience'] },
    'settings-audience': { controls: ['c_personal.aud_classes_title', 'c_personal.aur_fields_title', 'c_personal.aud_busy_show'], go: ['workspace-calendar', 'workspace-notes'] },
    'settings-locked-area': { controls: ['c_personal.lck_methods', 'c_personal.lck_unlock', 'c_personal.lck_release'], go: ['workspace-notes', 'workspace-security'] },
    'settings-join-approval': { controls: ['c_personal.jap_set_open', 'c_personal.jap_set_approve', 'c_personal.jap_history_title'], go: ['node-sharing'] },
    'settings-mesh-health': { controls: ['c_personal.mhl_all_title', 'c_personal.mhl_retry_one', 'c_personal.mst_attention_title'], go: ['node-sharing', 'node-health'] },
    'settings-two-node-check': { controls: ['c_personal.tnc_run', 'c_personal.tnc_latest_title', 'c_personal.tnc_copy'], go: ['node-sharing'] },
    'settings-sites': { controls: ['c_personal.sit_make', 'c_personal.sit_edit'], go: ['settings-articles', 'settings-domains'] },
    'settings-toolkits': { controls: ['c_zo_sites.tk_parcel_edit', 'c_zo_sites.tp_title', 'c_zo_sites.tk_import_title'], go: ['settings-sites'] },
    'settings-articles': { controls: ['c_personal.lpo_start', 'c_personal.lpo_save', 'c_personal.lpo_publish'], go: ['posts'] },
    'settings-relationships': { controls: ['c_personal.rrl_tie_send', 'c_personal.rrl_tie_approve', 'c_personal.rrl_tie_rename'], go: ['settings-audience', 'household'] },
    'settings-voice-print': { controls: ['c_personal.pas_print_start', 'c_personal.pas_print_refresh', 'c_personal.pas_print_delete'], go: ['settings-sound'] },
    'settings-tools': { controls: ['c_personal.tcs_who_label', 'c_personal.tcs_asks', 'c_personal.apm_refusals'], go: ['assistant-keys', 'settings-memory'] },
    'settings-memory': { controls: ['c_personal.mem_turn_off', 'c_personal.mem_keep', 'c_personal.mem_save'], go: ['settings-tools'] },
    'workspace-security': { controls: ['c_personal.sec_turn_on', 'c_personal.sec_pk_add', 'c_personal.gst_pin_title'], go: ['workspace-connections', 'settings-locked-area'] },
    'workspace-services': { controls: ['c_personal.svc_find', 'c_personal.srp_start', 'c_personal.svc_test'], go: ['workspace-connections', 'settings-interfaces'] },
    'workspace-payments': { controls: ['c_personal.pay_holder', 'c_personal.pay_handle_add', 'c_personal.pay_providers_title'], go: ['workspace-connections'] },
    // Work row W-1117.
    'workspace-outside-money': { controls: ['c_outsidemoney.read_now', 'c_outsidemoney.bank_add', 'c_outsidemoney.disconnect'], go: ['workspace-connections', 'workspace-payments'] },
    // Work row W-1108.
    'settings-connection-offer': { controls: ['c_connlist.now', 'c_connlist.later', 'c_connlist.phone'], go: ['workspace-services', 'workspace-connections'] },
    // W-1118.
    'settings-outside-chats': { controls: ['c_personal.clk_way', 'c_personal.clk_start', 'c_personal.clk_unlink'], go: ['node-bundles', 'outside'] },
    'workspace-connections': { controls: ['c_personal.create_key', 'c_personal.save_secret', 'c_personal.cred_stop'], go: ['workspace-services', 'workspace-security'] },
    'assistant-keys': { controls: ['c_personal.aks_save_order', 'c_personal.aks_stop_using', 'c_personal.aks_share_title'], go: ['settings-tools', 'node-assistant-start'] },
    'settings-interfaces': { controls: ['c_personal.ifc_pair_approve', 'c_personal.ifc_install_button', 'c_personal.ifc_key_create'], go: ['settings-notifications', 'device-pair'], guide: 'assistant-app' },
    'settings-notifications': { controls: ['c_personal.phn_here_turn_on', 'c_personal.phn_what_title', 'c_personal.phn_quiet_on'], go: ['settings-interfaces', 'device-settings'], guide: 'assistant-phone' },
    'settings-sound': { controls: ['c_personal.mdp_output', 'c_personal.mdp_audio', 'c_personal.mdp_cap_on'], go: ['workspace-services', 'settings-voice-print'], guide: 'assistant-speaker' },
    'device-settings': { controls: ['c_app.install_button', 'c_app.location_enable', 'c_app.on_this_device'], go: ['settings-notifications', 'settings-interfaces'] },
    'settings-boxes': { controls: ['c_personal.nbx_use_this', 'c_personal.nbx_measure', 'c_personal.nbx_find_go'], go: ['node-zone', 'settings-domains'] },
    'settings-sharing': { controls: ['c_personal.cns_share', 'c_personal.cns_withdraw', 'c_personal.cns_history'], go: ['node-sharing', 'settings-copies'] },
    'settings-copies': { controls: ['c_personal.rep_start_go', 'c_personal.rep_check', 'c_personal.rep_stop'], go: ['settings-sharing', 'node-backups'] },
    'settings-domains': { controls: ['c_personal.adr_address_add', 'c_personal.adr_check', 'c_personal.adr_cert_ask'], go: ['settings-boxes', 'node-zone'] },
    'settings-runs-where': { controls: ['c_personal.ncp_comm_title', 'c_personal.ncp_features_title', 'c_personal.ncp_comm_none_join'], go: ['node-home', 'node-sharing'] },
    'node-home': { controls: ['c_node.home.kits', 'c_personal.cmo_title', 'c_node.home.go'], go: ['node-health', 'node-sharing'] },
    'node-people': { controls: ['c_personal.people_invite_make', 'c_personal.people_search', 'c_personal.people_reset'], go: ['settings-join-approval', 'household'] },
    'node-health': { controls: ['c_personal.health_load', 'c_personal.nms_title', 'c_personal.bkd_health_open'], go: ['node-backups', 'node-commands'] },
    'node-backups': { controls: ['c_boxpages.bq_change', 'c_boxpages.bk_set', 'c_personal.bkd_make_now'], go: ['settings-copies', 'node-health'] },
    'node-data': { controls: ['c_node.data.filter', 'c_node.data.audience', 'c_node.data.assistant'], go: ['settings-sharing', 'settings-tools'] },
    'node-sharing': { controls: ['c_personal.jrq_send', 'c_personal.jrq_approve', 'c_personal.cnn_connect'], go: ['settings-sharing', 'settings-join-approval'] },
    'node-bundles': { controls: ['c_personal.bnd_who_label', 'c_personal.bnd_add', 'c_personal.bnd_check'], go: ['settings-tools', 'workspace-services'] },
    'node-parity': { controls: ['c_personal.pty_filter_not_seen', 'c_personal.pty_save', 'c_personal.pty_copy'], go: ['node-bundles'] },
    'node-media-worker': { controls: ['c_personal.mwk_turn_on', 'c_personal.mwk_programs_title', 'c_personal.mwk_jobs_title'], go: ['workspace-content'] },
    'node-assistant-start': { controls: ['c_personal.afl_try_send', 'c_personal.afl_own_title', 'c_personal.afl_own_link'], go: ['workspace-home', 'assistant-keys'] },
    'node-assistant-shared': { controls: ['c_personal.afl_set_title', 'c_personal.afl_daily', 'c_personal.afl_open_start'], go: ['node-assistant-start', 'assistant-keys'] },
    'node-assistant-agent': { controls: ['c_personal.cab_save', 'c_personal.cab_enabled', 'c_personal.cab_every_turn'], go: ['node-commands', 'node-lab'] },
    'node-commands': { controls: ['c_personal.acl_run', 'c_personal.acl_approve', 'c_personal.acl_show_result'], go: ['node-health', 'node-lab'] },
    'node-lab': { controls: ['c_personal.acl_lab_save', 'c_personal.acl_lab_status', 'c_personal.acl_lab_export'], go: ['settings-tools', 'node-commands'] },
    'node-reach': { controls: ['c_personal.tun_save', 'c_personal.tun_auto_title', 'c_personal.tun_check_now'], go: ['node-exposed', 'settings-domains'] },
    'node-zone': { controls: ['c_personal.znr_save', 'c_personal.znr_children_title', 'c_personal.znr_relay_end'], go: ['settings-boxes', 'node-local-names'] },
    'node-local-names': { controls: ['c_personal.lcn_start', 'c_personal.lcn_entries_title', 'c_personal.lcn_test'], go: ['node-zone', 'node-reach'] },
    'node-exposed': { controls: ['c_personal.exp_start', 'c_personal.exp_odd_title', 'c_personal.exp_keep'], go: ['node-reach', 'node-bundles'] },
    'node-controls': { controls: ['c_personal.bxc_login_title', 'c_personal.bxc_password_new'], go: ['node-exposed', 'settings-box-sound'] },
    'settings-box-sound': { controls: ['c_personal.bxc_test', 'c_personal.bxc_output', 'c_personal.bxc_volume'], go: ['settings-sound', 'node-controls'] },
    'node-network': { controls: ['c_personal.pvn_start', 'c_personal.pvn_join_button', 'c_personal.pvn_move_title'], go: ['settings-boxes', 'node-exposed'] },
    'node-my-devices': { controls: ['c_personal.pdv_start', 'c_personal.pdv_add', 'c_personal.pdv_remove'], go: ['node-network', 'node-exposed'] },
    'node-signing': { controls: ['c_personal.sgp_start', 'c_personal.sgp_open', 'c_personal.sgp_test'], go: ['node-bundles', 'node-reach'] },
    'display-picker': { controls: ['c_personal.gst_unlock', 'c_personal.gst_guest', 'c_personal.gst_other_person'], go: ['workspace-security', 'household'], guide: 'assistant-tv' },
    'display-home': { controls: ['c_personal.scp_launcher_title', 'c_personal.scp_group_add', 'c_personal.scp_alert_full'], go: ['settings-tools', 'settings-interfaces'], guide: 'assistant-tv' },
    'display-guest': { controls: ['c_personal.gst_ask_send', 'c_personal.gst_leave'], go: ['display-picker'], guide: 'assistant-tv' },
    'broadcast-other-box': { controls: ['c_personal.awr_address', 'c_personal.coh_ask', 'c_personal.awr_open'], go: ['broadcast-send'] },
    'broadcast-send': { controls: ['c_personal.pbr_start', 'c_personal.pbr_paste_title', 'c_personal.pbr_running_title'], go: ['workspace-services'] },
    'setup-rehearsal': { controls: ['c_personal.srh_exit'], go: ['settings-home'] },
    // Setup flow wave V2 (W-0790): the pages of the setup flow.
    'setup-bootstrap': { controls: ['c_setup.bootstrap.btn_setup_db', 'c_setup.bootstrap.btn_apply_updates'], go: ['setup-wizard'], guide: 'docker' },
    'setup-flow': { controls: ['c_personal.sfl_see_places', 'c_personal.sfl_lock', 'c_personal.sfl_generate'], go: ['jurisdiction-browser', 'operator-home'] },
    'setup-personal': { controls: ['c_personal.frs_kind_title', 'c_personal.frs_finish_button'], go: ['setup-stage', 'settings-home'] },
    'setup-stage': { controls: ['c_setupcard.stage_next', 'c_setupcard.card_skip', 'c_setupcard.stage_all'], go: ['workspace-home', 'setup-rehearsal'] },
    'setup-home': { controls: ['c_setupstage8.home_locate', 'c_setupstage8.home_search', 'c_setupstage8.home_declare'], go: ['residency'] },
    /* Lane T1: the door of the grand tour of the guides (Pages/Tour/Flows.vue). */
    'tour-flows': { controls: ['c_flow_tour.start', 'c_flow_tour.chapters_h'], go: ['learn-flows'] },
    'setup-walk': { controls: ['c_setupstage8.walk_next', 'c_setupstage8.walk_deeper', 'c_setupstage8.walk_finish'], go: ['tour-index', 'journeys'] },
    'setup-data': { controls: ['c_setupstage8.data_open', 'c_setupstage8.data_downloads'], go: ['setup-stage', 'learn'] },
    'setup-rules': { controls: ['c_setupstage8.rules_keep', 'c_setupstage8.rules_change', 'c_setupstage8.rules_save'], go: ['setup-stage', 'amendments'] },
    'setup-roles': { controls: ['c_setupstage8.roles_save', 'c_setupstage8.roles_skip', 'c_setupstage8.roles_console'], go: ['setup-stage', 'operator-roles'] },
    'setup-host': { controls: ['c_setupstage8.save', 'c_setupstage8.host_queue'], go: ['setup-stage', 'operator-mesh'] },
    'setup-money': { controls: ['c_setuppersonal.money_wallet_open_button', 'c_setuppersonal.money_continue'], go: ['wallet', 'marketplace'] },
    'setup-stage-step': { controls: ['c_setupcard.stage_next', 'c_setupcard.card_skip', 'c_setupcard.stage_open_owner'], go: ['setup-stage', 'setup-rehearsal'] },
    'setup-mode': { controls: ['c_setup.mode_fork.solo_title', 'c_setup.mode_fork.join_title'], go: ['setup-operator', 'setup-join'] },
    'setup-operator': { controls: ['c_setup.operator_setup.btn_create_account', 'c_setup.operator_setup.btn_save', 'c_setup.operator_setup.btn_turn_on_all'], go: ['setup-mode', 'operator-roles'] },
    'setup-join': { controls: ['c_setup.join_host.btn_discover', 'c_setup.join_host.btn_join', 'c_setup.join_host.btn_resume'], go: ['setup-mode', 'operator-mesh'] },
    // Guest calls (W-0790): the pages of a person with no account.
    'guest-call': { controls: ['c_guestcall.raise_hand', 'c_guestcall.send', 'c_guestcall.leave'], go: ['guest-call-after', 'onboarding'] },
    'guest-call-after': { controls: ['c_guestcall.after_yes', 'c_guestcall.after_no'], go: ['onboarding', 'front-door'] },
    'device-pair': { controls: ['c_personal.dvs_pair_step_2', 'c_personal.dvs_pair_step_3', 'c_personal.dvs_pair_again'], go: ['settings-interfaces'], guide: 'assistant-tv' },
    'search': { controls: ['c_frame.search_go'], go: ['workspace-home'] },
    'device-remote': { controls: ['c_personal.rmt_key_enter', 'c_personal.rmt_key_back', 'c_personal.rmt_type_send'], go: ['settings-interfaces'], guide: 'assistant-tv' },
    'device-car': { controls: ['c_personal.dvs_car_lead', 'c_personal.dvs_car_send'], go: ['settings-interfaces'], guide: 'assistant-app' },
    'settings-notifier': { controls: ['c_personal.ntf_save', 'c_personal.ntf_presence_mark_home', 'c_personal.ntf_record_refresh'], go: ['settings-watches', 'settings-notifications'] },
    'settings-watches': { controls: ['c_personal.wch_new_save', 'c_personal.wch_cancel', 'c_personal.wch_refresh'], go: ['settings-notifier'] },
    'settings-map': { controls: ['c_personal.mpc_person_start', 'c_personal.mpc_person_hide', 'c_personal.mpc_node_start'], go: ['atlas', 'profile-settings'] },
    'settings-economy-achievements': { controls: ['c_personal.mls_eco_all', 'c_personal.mls_eco_show'], go: ['profile-settings'] },
    'settings-record-translation': { controls: ['c_personal.rtr_find_language', 'c_personal.rtr_save', 'c_personal.rtr_retry'], go: ['settings-interfaces'] },
    'settings-calendar-sync': { controls: ['c_personal.dav_make', 'c_personal.dav_copy', 'c_personal.dav_revoke'], go: ['workspace-calendar', 'workspace-contacts'] },
    'settings-my-data': { controls: ['c_personal.ace_start', 'c_personal.ace_get_link', 'c_personal.ace_close_button'], go: ['household', 'workspace-connections'] },
    'node-update': { controls: ['c_personal.nup_check', 'c_personal.nup_rollback'], go: ['node-backups', 'node-change-lab'] },
    'node-community-dormant': { controls: ['c_personal.lin_open_backups'], go: ['node-backups', 'node-update'] },
    'node-kind': { controls: ['c_personal.sat_join_ask', 'c_personal.sat_sync_now', 'c_personal.sat_voice_title'], go: ['settings-mesh-health', 'settings-own-sync'] },
    'settings-mail': { controls: ['c_personal.nml_confirm_send', 'c_personal.nml_key_make', 'c_personal.nml_check'], go: ['workspace-inbox', 'node-bundles'] },
    'settings-import': { controls: ['c_personal.imp_copy'], go: ['workspace-notes', 'workspace-media'] },
    'settings-profile-card': { controls: ['c_personal.pfc_add', 'c_personal.pfc_check', 'c_personal.pfc_ex_ask'], go: ['settings-sharing', 'workspace-contacts'] },
    'settings-post-copies': { controls: ['c_personal.mdc_remove_now', 'c_personal.mdc_save'], go: ['settings-sharing'] },
    'settings-credential-homes': { controls: ['c_personal.crh_add_button', 'c_personal.crh_remove'], go: ['workspace-connections', 'settings-sharing'] },
    'settings-node-care': { controls: ['c_personal.nwc_ask_go', 'c_personal.nwc_home_stop'], go: ['node-backups', 'settings-sharing'] },
    'economy-linked': { controls: ['c_personal.sec_eco_pay'], go: ['economy-work'] },
    'settings-folders': { controls: ['c_personal.hsh_make', 'c_personal.hsh_save', 'c_personal.hsh_revoke'], go: ['household', 'settings-calendar-sync'] },
    'settings-own-sync': { controls: ['c_personal.hsh_allow', 'c_personal.hsh_sync_now', 'c_personal.hsh_keep_here'], go: ['settings-sharing', 'workspace-calendar'] },
    'node-change-lab': { controls: ['c_personal.lab_switch_on', 'c_personal.lab_copy_open', 'c_personal.lab_rollback'], go: ['node-lab', 'node-backups'] },
    'node-code-work': { controls: ['c_personal.cdw_ask_send', 'c_personal.cdw_approve', 'c_personal.cdw_offer'], go: ['node-change-lab', 'node-backups'] },
    // W-0667: the home cut-over list.
    'household-cutover': { controls: ['c_zo_sites.hc_add', 'c_zo_sites.hc_seen', 'c_zo_sites.hc_moved'], go: ['workspace-devices', 'household'] },
    'settings-voice-sounds': { controls: ['c_personal.vsn_save', 'c_personal.vsn_save_room', 'c_personal.vsn_refresh'], go: ['household', 'settings-sound'] },
    'settings-signup-credits': { controls: ['c_personal.suc_save', 'c_personal.suc_code_on'], go: ['workspace-services'] },
    'settings-assistant-voices': { controls: ['c_personal.bvc_voice_label', 'c_personal.bvc_name_label'], go: ['assistant-keys', 'settings-sound'] },
    'settings-assistant-modes': { controls: ['c_personal.amd_use_here', 'c_personal.amd_add', 'c_personal.amd_edit'], go: ['display-screens'] },
    'machines': { controls: ['c_personal.mon_read_now', 'c_personal.mon_save', 'c_personal.mon_client_mark'], go: ['workspace-services', 'settings-notifier'] },
    'machines-graph': { controls: ['c_personal.nvc_none_title'], go: ['machines'] },
    'display-screens': { controls: ['c_personal.lay_layouts', 'c_personal.lay_back', 'c_personal.lay_undo'], go: ['settings-assistant-modes', 'display-home'] },
    'display-box': { controls: ['c_personal.dbx_save', 'c_personal.dbx_drive_eject', 'c_personal.dbx_bt_scan'], go: ['settings-interfaces', 'household'] },
    /* Wave W (W-0708): the pages that had no Learn text. Community, operator, sign-in and welcome pages. */
    'federation-console': { controls: ['c_jurisdictions.federation.btn_discover', 'c_jurisdictions.federation.btn_handshake', 'c_jurisdictions.federation.btn_request'], go: ['operator-mesh', 'settings-sharing'] },
    'first-start': { controls: ['c_flow.btn_next', 'c_flow.btn_back'], go: ['space-box-setup', 'settings-home'] },
    'front-door': { controls: ['c_setuppeople.cover_join', 'c_setuppeople.cover_sign_in'], go: ['onboarding', 'sign-in'] },
    'jurisdiction-browser': { controls: ['places.search', 'places.open', 'places.explore_inside'], go: ['atlas', 'residency'] },
    'operator-node': { controls: ['c_host.node.mode', 'c_host.node.save'], go: ['node-kind', 'operator-home'] },
    'operator-operations': { controls: ['c_operator_pages.operations.save', 'c_operator_pages.operations.instance_class_submit'], go: ['node-health', 'operator-home'] },
    'org-mine': { controls: ['c_orgspace.start_org', 'c_orgspace.mem_accept', 'c_orgspace.mem_import_go'], go: ['org-registry', 'space-organizations'] },
    'role-explorer': { controls: ['c_explore.browse_places', 'c_explore.learn_role', 'c_civic_frame.ra_rx_journeys'], go: ['journeys', 'tour-index'] },
    'room-new': { controls: ['places.message_new.name_label', 'places.message_new.submit'], go: ['rooms', 'workspace-messages'] },
    'rooms': { controls: ['c_personal.pmg_rooms_new', 'places.messages.create_link', 'places.messages.open_conversation'], go: ['room-new', 'workspace-messages'] },
    'setup-wizard': { controls: ['c_setup.bootstrap.btn_setup_db'], go: ['setup-bootstrap', 'setup-mode'] },
    'sign-in-forgot': { controls: ['c_personal.nml_forgot_field', 'c_personal.nml_forgot_send', 'c_personal.nml_forgot_back'], go: ['sign-in'] },
    'sign-in-verify': { controls: ['c_front.twofactor.field', 'c_front.twofactor.submit', 'c_front.twofactor.passkey'], go: ['sign-in', 'workspace-security'] },
    'simworld': { controls: ['c_operator_pages.sim_console.start_run', 'c_operator_pages.sim_console.halt_run', 'c_operator_pages.sim_console.resume_run'], go: ['operator-home', 'coverage'] },
    'support-report': { controls: ['c_front.report.body_label', 'c_front.report.submit', 'c_civic_frame.rc_rp_my_reports'], go: ['support-tickets'] },
    'tour-index': { controls: ['c_front.index.start_tour', 'c_civic_frame.ra_rx_journeys'], go: ['tour-flows', 'journeys'] },
    'video-manager': { controls: ['c_front.video_manager.title_label', 'c_front.video_manager.submit'], go: ['videos', 'material-manager'] },
};

/** The catalogue key part of a page id: dashes become underscores. */
export function learnSlug(id) {
    return String(id).replace(/-/g, '_');
}

/** The Learn text of one page as catalogue keys (with the c_personal. prefix), or null. */
export function pageLearnKeys(id) {
    const row = PAGE_LEARN[id];
    if (!row) return null;
    const base = 'c_personal.lrn_' + learnSlug(id);
    return {
        learn: base + '_learn',
        steps: row.controls.map((control, i) => ({
            do: `${base}_s${i + 1}_do`,
            detail: `${base}_s${i + 1}_detail`,
            control,
        })),
        not: base + '_not',
        go: row.go,
        guide: row.guide ?? null,
    };
}

/** Every catalogue key of every row, without the c_personal. prefix. */
export function pageLearnCatalogueKeys() {
    return Object.keys(PAGE_LEARN).flatMap((id) => {
        const keys = pageLearnKeys(id);
        return [keys.learn, keys.not, ...keys.steps.flatMap((s) => [s.do, s.detail])]
            .map((key) => key.replace(/^c_personal\./, ''));
    });
}

/** The path part of an address: no query, no anchor, no closing slash. */
function pathOf(href) {
    const path = String(href || '').split(/[?#]/)[0];
    return path.length > 1 ? path.replace(/\/+$/, '') : path;
}

/**
 * The page row for an Inertia address, from a list of registry pages. A row whose address has a
 * query (/civic/record?tab=settings) wins over a row of the same path when the query matches.
 * With no row of the same path, a row whose `match` pattern takes the path is used.
 */
export function pageForUrl(url, pages) {
    const path = pathOf(url);
    const query = new URLSearchParams(String(url || '').split('#')[0].split('?')[1] || '');
    const same = pages.filter((p) => p.href && p.href.startsWith('/') && pathOf(p.href) === path);
    const withQuery = same.find((p) => {
        const want = new URLSearchParams(p.href.split('?')[1] || '');
        return [...want.keys()].length > 0 && [...want].every(([k, v]) => query.get(k) === v);
    });
    const exact = withQuery ?? same.find((p) => !p.href.includes('?'));
    if (exact) return exact;
    // A row whose page has many addresses (the page of one setup stage) names them in `match`.
    return pages.find((p) => p.match && new RegExp(p.match).test(path)) ?? null;
}
