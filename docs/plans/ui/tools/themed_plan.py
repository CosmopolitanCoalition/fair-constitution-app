"""The themed plan of the frozen list (desk, 2026-12-20). Writes status.json key `plan`. Adds no row."""
import json, io, re
def R(s):
    out = []
    for t in s.replace(',', ' ').split():
        if '-' in t:
            a, b = t.split('-'); out += ['W-%04d' % i for i in range(int(a), int(b) + 1)]
        else: out.append('W-%04d' % int(t))
    return out
W = [
 ('Wave T', 'Finish the rulings and the tours', 'Every ruling of the night of 2026-12-19 is complete in the code, and the tour covers what was built.', [
  ('Tours', 'All four rows change the same tour player and its script.', '1024 1028 1029 1030'),
  ('Left-overs of the rulings', 'Each row finishes a part that waves Q, R and S left open in mesh, transcripts, institutions, residency and tables.', '1073 1075 1076 1077 1078 1079 1080 1082 1083 1086 1089 1091'),
  ('First start', 'All four rows are steps of the first-start flow.', '835 837 838 839')]),
 ('Wave U', 'Speak, hear and continue on any screen', 'A person does any act by voice, gets told when something needs them, and continues on another screen where they stopped.', [
  ('Spoken civic acts', 'Each row lets the assistant file one kind of act by voice through the same confirm-and-file path.', '904 905 909 910 911 914 971 962'),
  ('Go to a page or an item by voice', 'All rows use the one page register to move the screen by a spoken name.', '912 913 597 598 924 1027'),
  ('Notices that reach the person', 'All rows go through the one notifier: what is sent, to which device, and what opens on a tap.', '916 918 919 920 736 737 963'),
  ('Work follows the person', 'All rows keep one state per person (conversation, draft, last page, player) and show it on the next screen.', '588 589 590 591 592 594 927'),
  ('Shared screens: TV, car, tablet', 'All rows are input on a screen that is not a private phone: remote keys, touch, a guard for a ballot, hand-off by code.', '921 922 923 917 926 975 931 932 933 934'),
  ('The frame around every page', 'All rows change the one frame: shortcuts, search, connection state, captions, attaching a file.', '928 929 930 935 936')]),
 ('Wave V', 'A guided flow with practice for every office', 'Every office and procedure has a guide that a new person can follow, with a practice run that proves it.', [
  ('The flow engine and its checks', 'All rows change the engine, its linter or its cards, not one flow.', '850 856 858 859 860 866 867 868 901 902 1022 984'),
  ('Resident and voter', 'Flows a resident starts: residency, petition, referendum, standing for office, speaking in a hall, a constitutional challenge.', '869 870 872 873 874 875'),
  ('Legislature and election board', 'Flows of a legislator, a Speaker, a committee and the election board; they share the chamber practice world.', '862 876 877 878 879 880 881 882'),
  ('Executive and courts', 'Flows of an executive, a department, a judge and an advocate; they share the court and order practice world.', '863 883 884 885 886 888'),
  ('Organizations', 'Flows of a founder, a board, workers and shareholders; they share the organization practice world.', '864 894 895 896 897 898'),
  ('A live procedure on several screens', 'All four rows use one live sync so each participant sees their own step of the same sitting.', '889 890 891 892')]),
 ('Wave W', 'The assistant: keys, tools, memory, permissions', 'The assistant works from the first sign-in with a chosen brain, has a tool for each thing it may do, remembers, and never shows a locked item.', [
  ('Brain, keys and the chat service', 'All rows are the one service behind the drawer: which model answers, with which key, and how the conversation is kept short.', '518 519 523 524 530 631 744'),
  ('Tools the assistant can call', 'Each row adds tools to the one tool catalogue with per-owner switches.', '525 596 599 600 601 602 566 763 915'),
  ('Memory, modes and voices', 'All rows change how the assistant behaves between turns: what it remembers, its mode, its voice, undo.', '517 558 509 731 732 733 735 553'),
  ('Who may see what', 'All rows go through the one permission check: audience rings, a locked folder, leak tests.', '522 504 607 608 609 761'),
  ('Personal and shared lists', 'All rows are owned lists (calendars, tasks, notes, contacts) and who in a household or organization sets them.', '603 604 605 557 682 719 720'),
  ('Voice in the rooms', 'All rows are the voice loop and room sound: quality, several microphones, music by room, screen layouts, satellites.', '551 554 560 563 621 734 725 726')]),
 ('Wave X', 'Community law: the acts and rules still missing', 'Every act the constitution names can be filed, and a rule set in a parent place reaches its child places.', [
  ('Courts', 'All rows are court acts and how courts link: review of an order, dissolution, findings, parent court, subject courts.', '684 685 687 688 707 711'),
  ('Legislature and committees', 'All rows are records and rules of a sitting body: hours, minutes, committee seats and presence, an act not applied.', '938 940 941 947 692 696 701 1060 686'),
  ('Rules of a place', 'All rows are settings and articles of a jurisdiction and how they pass down the tree.', '709 710 712 714 715 716 717 721'),
  ('Public record and finance', 'All rows are what the public reads: finance acts, endorsements, short links, translated records, founding text, milestones.', '703 705 706 700 698 965 1085'),
  ('Organizations in public', 'All three rows are how an organization shows itself: meetings public or private, motions and records, the atlas.', '697 699 693'),
  ('Speed and safety', 'All rows keep pages fast and safe on small hardware: map pages, database settings, stopped work, account close, security gaps.', '670 671 672 988 848 651 718 587')]),
 ('Wave Y', 'Boxes that work together', 'A new box starts complete, links to other boxes by request and approval, shares what its owner chooses, and installs from a stick.', [
  ('What a box starts with', 'All rows are the parts and kits of one box and its household.', '575 494 533 493 491 492 550 526 747'),
  ('Links between boxes', 'All rows use the one signed link: naming, approval, health, blocking, receipts, handing authority.', '612 613 615 528 619 691 695 690'),
  ('Finding and reaching a box', 'All rows are addresses: the community name tree, relay behind a router, nearest box, pairing by code.', '497 499 500 510 702 453'),
  ('Sharing across boxes', 'All rows move owned data between boxes with consent: grants, sealed copies, keys, folders, media, the economy.', '503 505 681 704 729 754 506'),
  ('Installers', 'All rows are how a box is made: the Debian answer file, the USB stick, live mode, fleet update, the Windows template, the travel box.', '791 813 814 795 1026 723'),
  ('Pages, help and studies', 'Rows that tidy pages and write what the owner reads; and three studies that end in a document.', '579 555 1033 708 520 678 849 976 977')]),
 ('Wave Z', 'Messages, media and websites', 'A household talks, posts, plays and publishes from its own box, and an organization runs its website on a node.', [
  ('Messaging and the social feed', 'All rows are posts and messages between people: the feed, kinds of post, profile, import, translate.', '546 541 827 679 694 749 751 752'),
  ('Video and content work', 'All rows are the one media worker and the content projects it serves.', '449 633 634 635 636 637 639 640'),
  ('Library and player', 'All rows are playing and describing media, the workflow editor, and the language package.', '727 745 755 446'),
  ('Broadcast and outside posts', 'All rows send a room or a post outward: live stream, repeater, co-hosts, a post queue, decks.', '542 544 545 642 644 645 646 647'),
  ('Workouts', 'All six rows are one feature with one data model.', '625-630'),
  ('Websites on a node', 'All rows give a node site what his WordPress sites do today.', '1034 1035 1036 1039 1043 1044 1045 1047 1048 1049 1051 1053')]),
]
D = [
 ('Desk batch 1', 'See the new pages in a browser (Defiant, his Edge is signed in)', 'Every page built since wave Q is seen on a real screen, with a capture.', '830 831 832 833 834 1061 1062 1081 1088 787 828 574 632'),
 ('Desk batch 2', 'Walk first start and setup on Voyager and Vinculum', 'The whole first-start flow is walked on a real box. Needs his sign-in in Edge on both boxes.', '767 769 771 772 773 774 775 778 788 789 1087 1090 836 799 823'),
 ('Desk batch 3', 'Two boxes together (Voyager and Vinculum)', 'The mesh copy, sharing and household rules are proven between two real boxes.', '1063 1065 1064 617 618 620 668 780 810 820 822 779'),
 ('Desk batch 4', 'Sound, speed and safety on the boxes', 'Voice works on each box, sizes and times are measured, the full test runs are recorded, and the snapshot gate is read.', '840 992 1031 1032 854 514 807 841 842 661 648 985'),
]
MOVE_OP = R('770 777 782 784 785 781'); MOVE_DEF = R('515 535 843 855 955 1074 790 776')
def main():
    st = json.load(io.open('status.json', encoding='utf-8')); P = st['plan']; base = set(P['baseline_ids'])
    waves = []
    for name, label, goal, lanes in W:
        ls = [{'area': a, 'connected': c, 'rows': R(r)} for a, c, r in lanes]
        waves.append({'name': name, 'label': label, 'goal': goal, 'kind': 'code', 'lanes': ls, 'rows': [i for l in ls for i in l['rows']]})
    for name, label, goal, r in D: waves.append({'name': name, 'label': label, 'goal': goal, 'kind': 'desk', 'rows': R(r)})
    waiting = [dict(g) for g in P['waiting']]
    waiting.append({'group': 'a real device or a second person at a camera (moved from the desk batches)', 'rows': MOVE_OP})
    deferred = sorted(set(P['deferred']) | set(MOVE_DEF))
    seen = [i for w in waves for i in w['rows']] + [i for g in waiting for i in g['rows']] + deferred
    dup = sorted({i for i in seen if seen.count(i) > 1}); miss = sorted(base - set(seen)); extra = sorted(set(seen) - base)
    assert not dup and not miss and not extra, (dup, miss, extra)
    P.update({'waves': waves, 'waiting': waiting, 'deferred': deferred,
     'rule': 'The list is frozen from 2026-12-20 (operator order): 483 rows. No row is added unless the operator says so. What a wave does not finish stays in its own row, and the row stays open. Rows are grouped by the work they share, so one agent closes a lane together. The sizes are the judgement of the desk from the rows; a reading of each row against the code is in progress and corrects them. Rows that need the operator are last.'})
    json.dump(st, io.open('status.json', 'w', encoding='utf-8', newline='\n'), ensure_ascii=False, indent=1)
    print([(w['name'], len(w['rows'])) for w in waves], sum(len(g['rows']) for g in waiting), len(deferred))
main()
