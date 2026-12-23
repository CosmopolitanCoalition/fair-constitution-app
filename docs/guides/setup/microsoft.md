# Connect a Microsoft account

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/microsoft`.

The box copies the calendar, contacts and mail of an Outlook or Microsoft 365 account. It reads them and never changes them.

Open Microsoft: https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade

## What you need

- A Microsoft account, personal or from work.
- The right to register an app. A work account may need its administrator for this.

## Steps

1. Open the Microsoft Entra admin center and sign in. Open App registrations.
2. Choose New registration. Give the app a name you will know. For a personal account, choose the kind that includes personal Microsoft accounts.
3. Copy the return address from the setup page of this box. Add it as a redirect address of the type Web.
4. Open API permissions. Add the delegated read permissions of Microsoft Graph for calendars, contacts and mail.
5. Open Certificates and secrets. Make a client secret and copy its value at once. Microsoft shows it one time.
6. Copy the Application (client) ID from the Overview page into the setup page of this box. Paste the secret there too. It goes to the vault.
7. On the setup page, choose Sign in to Microsoft. Say yes to the permissions. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

Your calendar, contacts and mail show on this box within half an hour.

## When it does not work

- Microsoft asks for an administrator: the administrator of the work account must allow the app.
- The check says that the secret is wrong: copy the value of the secret, not its ID.
- The sign-in stopped after some months: the client secret ended. Make a new one and save it.

Go to the setup on this box: `/connections/services/microsoft/setup`
