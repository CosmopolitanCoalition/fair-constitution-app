# Connect a Twilio number for texts

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/texts`.

The box reads and sends text messages on your own Twilio number. Twilio charges for the number and for each message.

Open Twilio: https://console.twilio.com/

## What you need

- A Twilio account.
- A phone number in that account that can send and receive texts.

## Steps

1. Sign in to the Twilio Console.
2. If you have no number yet, open Phone Numbers and buy one that can send texts. In some countries Twilio asks for a registration first.
3. Open the front page of the Console and find Account Info. It shows the Account SID and the Auth Token.
4. Copy the Account SID and your number into the setup page of this box. Write the number with the plus sign and the country code.
5. Copy the Auth Token into the setup page too. It goes to the vault. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Your texts show on the page Texts.

## When it does not work

- The check says that the sign-in is refused: copy the Auth Token again.
- A text does not arrive: the Twilio Console shows the reason under Monitor, then Logs.

Go to the setup on this box: `/connections/services/texts/setup`
