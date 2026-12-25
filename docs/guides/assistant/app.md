# Set up the assistant in the app

Written by `scripts/learn/write_setup_docs.mjs` from the text of the app. Do not edit by hand.
The app shows the same guide on the Learn page at `/learn?guide=assistant-app`.

The assistant opens from every page of the app. You can type to it. You can also speak to it when your browser supports speech to text.

## What you need

1. An account on this box, and a browser on a phone or a computer.
2. A language model for free questions. Your own key goes on the Assistant keys page. The box may also share one model with everyone. With no model, the assistant answers set requests only.
3. For speech, a browser that turns speech into text, and permission to use the microphone.

## Steps

1. Sign in to this box.
2. Open the assistant with the assistant button. It opens on every page.
3. Type a request in the box and select Send.
4. To speak, select Speak and say your request. The words fill the box. Select Send when they are right. Select Stop listening to stop early.
5. To use the app like a phone app, open Settings, then Apps and devices, and select Install the app.

## Check that it works

1. Ask: what is on today. The answer shows in the drawer. A spoken turn from the room microphone also shows on the Assistant page.
2. When the Speak button does not show, this browser cannot turn speech into text. Typing still works.

## What it may do

1. It acts only as you. It can do what you may do right now, and nothing more.
2. It uses the tools that are switched on for you on the Assistant tools page.
3. A tool that changes something shows the card Approval needed. It runs only after you select Approve.

## What it may not do

1. It cannot use a tool that you, your household or the box switched off.
2. It cannot run a changing tool without your approval. Select Reject to stop it.
3. In the browser, speech to text is done by the browser. The box keeps the text of the turn, not a sound recording.

## Pages it uses

- Assistants: `/workspace/jarvis`
- Assistant tools: `/settings/tools`
- Assistant keys: `/assistant-keys`
- Apps and devices: `/settings/interfaces`
