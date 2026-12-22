# Alexa and the telephone reach the assistant

This guide is for the owner of a node. Both ways reach the same assistant as a room microphone:
the same tools, your own permissions, the same approval cards.

## Alexa

You need an Amazon developer account. The skill stays private to your Amazon account.

1. On the node open Connections. Make a key with the scope `assistant:alexa` only. Copy it once.
2. In the Alexa developer console make a custom skill. Paste `scripts/alexa/interaction-model.example.json`
   as its model. Change the invocation name to the words you want to say.
3. Set the endpoint of the skill to `https://<your node>/api/v1/assistant/alexa` (HTTPS, the address
   people reach your node at).
4. Turn on account linking for the skill, so each request carries the key of step 1 as its access token.
   A skill with your own code can send the key as `Authorization: Bearer <key>` instead.
5. Optional: put the id of the skill in `.env` as `ALEXA_SKILL_ID`. The node then refuses every other skill.
6. Say: "Alexa, ask <invocation name> what is on today".

What the node checks on every request: the key is live and has the scope `assistant:alexa`, the
request is not older than 150 seconds, and the skill is yours when `ALEXA_SKILL_ID` is set.
Remove the key under Connections and the skill stops at once.
A skill that you publish for other people also needs the Amazon request signature check. This node does not do that check. Keep the skill private.

## The telephone

You need a Twilio number on the page People outside the mesh.

1. Set a display PIN under Settings, Security.
2. On the number add the rule "The assistant answers my own call". Enter the number of your own telephone.
3. Call your Twilio number from that telephone. Key in the PIN, then the hash key. Then speak.
4. Say "goodbye" to end the call.

Only a call from your own number takes the rule. Every other caller follows the next rule. A caller
number can be faked, so the number alone opens nothing: the PIN does. Three wrong PINs end the call
and the call shows as missed. After five wrong PINs in 15 minutes, or 20 in one day, calls go to voicemail until the time is over. With no display PIN the call goes to voicemail. Nothing of the call is recorded.
