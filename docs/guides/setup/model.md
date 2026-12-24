# Connect a language model

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/model`.

With a language model, the assistant answers open questions. This page uses Claude from Anthropic as the example. Other providers work the same way.

## What you need

- An account at a model provider. Most providers charge for use.
- The name of the model you want to use.

## Steps

1. Sign in to the console of the provider. For Claude, this is the Claude Console.
2. Add a way to pay, and set a limit for each month.
3. Open the page for API keys. Make a key and name it after this box. For Claude, choose one workspace at Scope. Do not choose Organization.
4. Copy the key. Most providers show it one time.
5. On the setup page of this box, type the address and the name of the model as the provider writes them. Paste the key. It goes to the vault. Then run the check.

The company can change the names on its pages. Look for the closest name.

## What works after this

The assistant answers open questions with this model.

## When it does not work

- The check passes but the assistant does not answer: the check does not test the name of the model. Copy the name from the documentation of the provider.
- The name of the model is right but the assistant does not answer: the check does not test your credit. Look at the credit in the account of the provider.

Go to the setup on this box: `/connections/services/model/setup`
