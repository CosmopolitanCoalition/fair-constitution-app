# Fan-out plan (2026-12-09)

Index of all documents: `docs/README.md`.

Status: plan only. No agents are launched until the operator says so.
The list of work is the rubric (phase N4 for the Jarvis port, phase N6 for broadcast and communications).

## Order

```mermaid
flowchart LR
  P[Port the rest of Jarvis] --> T[Parity test on the demo box]
  T --> V[Rebuild Voyager as a fresh node]
  V --> O[User adoption and setup]
  B[Broadcast from own node] --> R[Repeater node] --> M[Co-host broadcasts]
  C[Messaging] --> Ph[Phone app]
  N[Node capability] --> Ph
```

## Lanes

| Lane | Work | Owns | Needs first |
|---|---|---|---|
| 1 Port | N4 Jarvis items | app/Services/Assistant, Components/Jarvis, voice-assistant, device-control | none |
| 2 Broadcast | N6 broadcast, providers, co-hosts | a new broadcast module and compose profile | LiveKit running on the node |
| 3 Repeater | N6 repeater | a new repeater compose profile and grant model | the broadcast stream format from lane 2 |
| 4 Communications | N6 messaging, bridges, phone app | app/Services/Matrix, Social, mobile wrapper | address model (N2) |

Shared files (routes, Connected services catalogue, locale files, work.json) are edited by one lane at a time.
Each lane lands small commits. A lane is done when its rubric done-when is seen on a box.

## Broadcast design (proposed)

```mermaid
flowchart LR
  Room[LiveKit room] --> Comp[Compositor on the broadcaster's node]
  Comp -->|direct| A[Provider A]
  Comp -->|direct| Bq[Provider B]
  Comp -->|one stream| Rep[Repeater node]
  Rep --> C[Provider C]
  Rep --> Dd[Provider D]
```

- The compositor joins the room with a broadcast token that the room host grants. A co-host's node does the same, so their stream keys never leave their node.
- LiveKit Egress can render a room and send it to RTMP addresses. It works with the LiveKit server it is attached to. For a room on another node, the broadcaster's node renders the page itself. This is the first thing to prove.
- Framing: two layouts, 1920x1080 and 1080x1920. Both at once costs two encodes.
- Repeater: takes one stream and copies it to each address without re-encoding. One framing per output set.
- Room members see who is broadcasting.
- Unknown until measured: CPU cost of one encode on Defiant, and which providers accept a plain RTMP address and key.

## Open choices (go to the rubric when the lane starts)

- Self-hosted repeater only, or also a hosted provider as a fallback.
- Whether a co-host broadcast needs approval each time or per person.
