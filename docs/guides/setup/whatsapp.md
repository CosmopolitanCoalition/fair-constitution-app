# Connect a WhatsApp Business number

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/whatsapp`.

With this connection, the assistant sends a message from your WhatsApp Business number after you approve it.

Open WhatsApp: https://developers.facebook.com/apps

## What you need

- A Meta app with the WhatsApp use case, and full control of the business portfolio.

## Steps

1. Open Meta for Developers and open your app. Open the WhatsApp use case, then API Setup.
2. Choose your number in the From list, or use the test number. Copy the phone number ID. It is not the telephone number.
3. Open the business settings of Meta. Choose System users and add one. Assign your app and your WhatsApp account to it.
4. Choose Generate token. Add business_management, whatsapp_business_management and whatsapp_business_messaging. Copy the token at once.
5. On the setup page of this box, paste the phone number ID and the access token. The token goes to the vault. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Ask the assistant to send a WhatsApp message. Approve the card. The message goes out.

## When it does not work

- The check says that the key is refused: the token ended. Make a new token and save it.
- A message is refused: Meta takes a free text only in the 24 hours after the person wrote to your number.
- A message from the test number is refused: add the receiver under To on the API Setup page of Meta.
- Meta says that the number is not registered: on the page Connected services, open WhatsApp, choose Try it, then Register my number for sending.

Go to the setup on this box: `/connections/services/whatsapp/setup`
