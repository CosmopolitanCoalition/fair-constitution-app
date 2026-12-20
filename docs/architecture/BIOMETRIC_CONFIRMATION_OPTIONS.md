# A second biometric check for confirmation, with no cloud service

Work row W-0977 (research). Written 2026-12-20. Checked against the code of that day.

## The question

Operator, 2026-12-19 (rubric `voice-shared-display`): with a working voice print, a vote on a shared
display may be confirmed by voice alone. Without it, an elevated act needs more than a voice. The
operator also named "a potential alternate or in conjunction biometric option for confirmation and a
screen in lack of such a situation."

This document compares three options a household box can use with no cloud service:

1. A passkey on the person's phone or watch. The fingerprint or the face is checked on that device.
2. A fingerprint reader on the box.
3. A face check by the camera of the box.

For each option it gives the hardware, the cost, what is stored and where, and how it joins the voice
check. It names one option for the build. The screen stays the fallback.

## What the code does today

These facts are read from the code. They are the base of the comparison.

- **The voice check.** A person may enrol a voice print. The room box makes the print from spoken
  phrases. The node keeps it sealed with the owner key of the person
  (`app/Services/Display/VoicePrints.php`). A heard voice only proposes a person, with the strength
  strong, weak or none (`app/Services/Display/SpeakerGate.php`, `propose`). A match signs nobody in.
- **What a shared display asks.** For an act of the whole household a strong match goes on. For a
  private item the display asks for the PIN or the passkey of the person. A locked area, a payment and
  a vote are refused by voice on a shared display (`SpeakerGate`, the class comment, acts `locked`,
  `payment`, `vote`).
- **The level of a record.** The engine writes how the person confirmed a filing: `screen`, `voice`,
  `voice_print` or `biometric` (`app/Domain/Engine/ConfirmedBy.php`). A secret ballot takes no mark.
- **The passkey step exists.** A person approves a waiting request with their own passkey. The node
  demands that the device checked the person (`userVerification: required`). The record then has the
  level `biometric` (`app/Http/Controllers/Personal/OverlayController.php`, `passkeyOptions` and
  `decidePasskey`; `app/Services/Auth/Passkeys.php`; `resources/js/lib/passkeys.js`,
  `approveWithPasskey`; routes `workspace.overlay.decide.passkey` in `routes/web.php`).
- **The screen step exists.** An approval on a screen is the level `screen` (`OverlayController`,
  the decide action).
- **No other biometric check exists.** The box has no code for a fingerprint reader and no code for a
  face check.

One limit of the passkey level is a fact of the standard, not of this code. The device answers
"the person was checked". It does not say how. A fingerprint, a face and the PIN of the device give
the same answer. The standard is WebAuthn Level 2, section 6.1, flag UV:
https://www.w3.org/TR/webauthn-2/

## The three options

### 1. A passkey on the person's phone or watch

| Point | Answer |
|---|---|
| Hardware | The phone the person has, with a fingerprint sensor or a face sensor. The box needs nothing new. A watch works only where the maker of the phone lets the watch unlock the passkey. The app does not depend on a watch. A hardware key with a fingerprint sensor (FIDO2) works too. |
| Cost | None for a person who has a phone. A hardware key is an optional purchase. Its price was not checked for this document. |
| What is stored on the node | Table `user_passkeys`: the id of the credential, the public key, a use counter. |
| What is stored on the device | The private key, in the secure hardware of the device. The fingerprint or the face of the person, in the same place. |
| What the node never has | The fingerprint. The face. The private key. |
| Cloud | The check runs between the browser of the phone and the node. No cloud call is part of it. The maker of the phone may copy the passkey to the maker's account. That is a setting of the phone, outside the node. A hardware key makes no copy. |
| Needs | The node is opened over HTTPS under a name. WebAuthn works only in a secure context. |
| Limits | The person must have the phone at hand. The node cannot tell a fingerprint from the PIN of the phone. A child with no phone has no passkey. |

How it joins the voice check:

- The voice proposes the person. The request then goes to the own phone of that person. The person
  approves it with the passkey. This path is built for a waiting approval request.
- With a strong voice match, the passkey is the second check. The two checks are of different kinds:
  a voice in the room, and a key in a device the person holds.
- With a weak match or no voice print, the passkey alone is the check. The person who holds the phone
  is the person who approves.
- The step that shows a QR code on the display for a phone near it (the hybrid transport of the
  standard) uses a relay service of the phone maker. That is a cloud service. The box does not use
  that step. The person opens the request on the phone, on the node's own page.

### 2. A fingerprint reader on the box

| Point | Answer |
|---|---|
| Hardware | One USB fingerprint reader for each box that takes confirmations. The reader must be on the list of the open driver library libfprint: https://fprint.freedesktop.org/supported-devices.html |
| Cost | One reader for each box. The price was not checked for this document. Check it at the time of purchase against the list above. |
| What is stored on the box | The fingerprint template of each enrolled finger, in the files of the fingerprint service of the box. Some readers keep the template inside the sensor. A new table would join a template to a person. |
| What the node never has | The picture of the finger. |
| Cloud | None. |
| Needs | New code: a helper on the box that asks the fingerprint service for a match, an enrolment flow for each person on each box, and a join of the result to the request. The passkey step of the browser was not seen to offer such a reader on the box (not tested for this document), so the plan counts on a helper. |
| Limits | The person must walk to the box. A display that is far from its box has no reader. A person enrols again on each box. The box holds biometric data of the household. The node cannot check that the reader resists a copy of a finger. |

How it joins the voice check:

- The voice proposes the person. The display asks for a finger. The helper answers which enrolled
  person matched. The request goes on when the two name the same person.
- With no voice print, the finger alone names the person.

### 3. A face check by the camera of the box

| Point | Answer |
|---|---|
| Hardware | A camera at each display. A plain camera accepts a photo of the person. A camera with infrared light is needed to refuse a photo. |
| Cost | One camera for each display. An infrared camera costs more than a plain one. The prices were not checked for this document. |
| What is stored on the box | A list of numbers for each enrolled face (a face print), as the voice print is stored today. It would be sealed with the owner key of the person. |
| What the node never needs to keep | The picture. It can be dropped after the numbers are made. |
| Cloud | None. An open program of this kind for a Linux box is Howdy: https://github.com/boltgolt/howdy |
| Needs | New code: a face model on the box, an enrolment flow, a helper, and a rule for light and distance. The model uses the processor of the box at each check. |
| Limits | It is the weakest of the three with a plain camera. Light, glasses and the growth of a child change the result. A camera that watches the room all the time is a change of the privacy of the household. Two relatives can match each other. |

How it joins the voice check:

- The face and the voice are taken at the same moment. Each one is a weak check. Two weak checks that
  name the same person can count as one strong match.
- It adds nothing when the person is out of the view of the camera.

## Comparison

| | Passkey on the own phone | Fingerprint reader on the box | Face check by the box camera |
|---|---|---|---|
| New hardware | None | One reader for each box | One camera for each display, infrared for a real check |
| New code | The join of an elevated spoken act to the passkey step that exists | A box helper, enrolment, a new table | A face model, a box helper, enrolment, a new table |
| Biometric data on the node | None | Fingerprint templates | Face prints |
| Who holds the proof | The person, in the phone | The box | The box |
| Works far from the box | Yes | No | Only in view of the camera |
| Strength of the check | Strong: a key in secure hardware, opened by the person | Medium: depends on the reader | Weak with a plain camera |
| Level of the record today | `biometric` | None yet | None yet |
| Cloud service | None in the check | None | None |

## The option for the build

**The passkey on the person's own phone, with the check of the person required.**

Reasons:

1. It is built for approval requests. The record level `biometric` exists. The build that is left is
   small.
2. The node keeps no fingerprint and no face. The other two options put biometric data of the
   household on a shared box.
3. It needs no purchase.
4. It works at each display of the household, also at a display with no box beside it.
5. It joins the voice check without a new sensor: the voice proposes the person and the phone of that
   person confirms.

What the build has to do:

1. On a shared display, an elevated spoken act with no strong voice print sends the request to the own
   phone of the proposed person, with the passkey step. Today a vote by voice on a shared display is
   refused (`SpeakerGate`, act `vote`).
2. With a strong voice print, the ruling of 2026-12-19 lets a vote on a shared display be confirmed
   by voice alone. The passkey is then offered, not required.
3. The secret ballot keeps its rule: its record takes no mark of the level (`ConfirmedBy`,
   `BALLOT_FORMS`).
4. A person with no passkey gets the screen step.

The fingerprint reader is the second choice. It fits a box that people stand in front of, and a
person with no phone. It is a separate build with a hardware purchase. The face check is not
recommended with a plain camera.

## The screen stays the fallback

When no biometric check is there, the person confirms on a screen: an approval on the person's own
signed-in device, or the PIN of the person at the display. This is the level `screen`. No option
above removes it.

## What this document did not check

- No price was checked. Each cost line says so.
- No reader and no camera was tested on a box.
- The passkey step was read in the code. It was not run on a phone for this document.
