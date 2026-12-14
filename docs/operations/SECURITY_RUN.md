# Security run

The operator's live run on one box. Each section is one area. Do the steps in order.
Use a test account made for the run. Never use a real person's account or password.

## Sign-in

Work row W-0655. The automatic tests are in `tests/Feature/SecuritySignInTest.php`.
The list of every place a secret is tried is `SecuritySignInTest::ENTRY_POINTS`.

### Before you start

1. On the box, run `php artisan migrate`. The table `sign_in_tries` must exist.
2. Run `php artisan signin:check`. You see the limits of each place. The defaults:
   5 wrong tries for one account from one address in 60 seconds,
   20 for one account from every address in 15 minutes (one address adds at most 5),
   50 for every account from one address in 15 minutes.
   API keys allow 300 from one address. Each number can be set in `.env` (see `config/signin.php`).
3. Make a test account, for example `run-test@<your node>`. Sign in once with it on a phone.
   Open Settings, Security. The "Wrong tries on your account" list is empty.
4. Check the address the node sees. Open Settings, Security, "Where you are signed in". The address of your phone
   must be the phone's own address, not the address of the box or of the proxy. If every session shows
   the same proxy address, all limits by address count every person together: fix the proxy first
   (it must pass the real address in X-Forwarded-For).

### Steps

| # | Try this | You should see |
|---|---|---|
| 1 | On the sign-in page, type the test account and a wrong password 5 times. | "These credentials do not match our records." each time. |
| 2 | Type it a 6th time with the right password. | "Too many login attempts. Please try again in N seconds." You are not signed in. |
| 3 | Do steps 1 and 2 with an email that has no account. | The same two messages. Nothing tells you the account does not exist. |
| 4 | Right after step 2, sign in with the right password from another device on another network (phone data). | You are signed in. One address cannot lock the person out. |
| 5 | Wait one minute. Sign in from the first device. | You are signed in. |
| 6 | Open Settings, Security on the test account. | "Wrong tries on your account" lists the wrong passwords and the refusal, with the device and the address. |
| 7 | As the operator, open Settings, Security. | "Wrong tries on this node" lists the tries, also those for the email with no account ("No such account or code"). |
| 8 | Turn on the second factor for the test account. Sign out, sign in, type 5 wrong codes, then the right code. | "That code is not right." 5 times, then the wait message. After one minute the right code works. |
| 9 | Sign in on two devices. On one, choose "Sign out everywhere else" under "Where you are signed in". Reload the other. | The other device shows the sign-in page. |
| 10 | Copy the session cookie of a signed-in browser into a second browser (browser developer tools). Use "Sign out everywhere else" from a third device. Reload the second browser. | The sign-in page. The copied cookie no longer works. |
| 11 | Sign in on a device. On the box run `php artisan user:reset-password run-test@<your node> --password='<new>'`. Reload the device. | The sign-in page. A new password signs out every place. |
| 12 | Make a key on Settings, Interfaces. Call `curl -H "Authorization: Bearer cga_<40 wrong letters>" https://<node>/api/v1/tasks` many times from one computer. | 401 "Missing or invalid API key." Then 429 after the limit. Another computer with a right key still works. |
| 13 | Make a calendar sync app password. In a phone calendar app, type a wrong app password 6 times. | The app is refused. After the 5th wrong try from one address the node answers 429. The right app password from another network works. |
| 14 | On a TV, start pairing. On your phone, type wrong pairing codes 5 times. | "This code is not right, or it ran out." Then "Too many wrong codes. Wait ten minutes and try again." |
| 15 | Let a pairing code run out (10 minutes), then type it. | The same "not right, or it ran out" answer. |
| 16 | On a shared display, type a member's display PIN wrong 5 times. | "That PIN is not right." Then "Too many wrong tries." The member reads the wrong tries on their Security page. |
| 17 | Open a TV screen sign-in link a second time (copy it from the TV's log). | "This link was already used." The owner sees "Screen sign-in link used again" on the Security page. |
| 18 | Close the test account on the box with `php artisan account:close` (see its help). Try: password, API key, app password, the TV key, a passkey, an outside sign-in provider. | Each is refused with the same answer as a wrong secret. |
| 19 | If a hold must end at once: `php artisan signin:release password run-test@<your node>`. | "The hold is ended." The person signs in from that address within a minute. |
| 20 | Run `php artisan signin:check --hours=2`. | The counts of wrong tries and refusals of the run, by place. |

### What is not part of this run

- A port scan and a restore on a blank machine are other sections.
- The operator console login (`/operator/login`) uses the same counts. Try it like step 1 with the operator user name.
- Delete the test account at the end of the run.
