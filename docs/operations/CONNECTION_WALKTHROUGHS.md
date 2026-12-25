# Connection walk-throughs

Last change: 2026-12-23. Box: Demo, https://demo.worldofstatecraft.org

This document shows how to connect each outside service to Statecraft. Each step names the exact page, the exact menu and the exact button.

How to read it:

- Words in **bold** or in "quotes" are the words on the screen.
- A **secret** is a password, a key or a token. Paste it yourself; the assistant never reads it. Do not send a secret in chat.
- The **return address** (redirect URI) is the address on this box where the provider sends you back after you sign in. It must be exactly the same at the provider.
- "(not confirmed)" or "(name not confirmed)" means that the provider page could not be read to check that name. Look for the closest name.
- The Statecraft labels were read in the code and the English word list. Nobody opened Demo in a browser for this document. Demo can run another version.
- The provider pages that need a sign-in were not opened. Their names come from the public help pages of the provider. Each section gives the help link that was read.
- Sign in at https://demo.worldofstatecraft.org in the same browser before you start.
- The services are in six groups. Section numbers such as "section 1" count inside their own group.

## Table of the services

"Person" is the link for your own connection. Where an organization can hold the account, the section gives the organization path too. The organization path always starts at https://demo.worldofstatecraft.org/organizations/mine .

### Group A: Meta

| Service | What you paste | Section | Statecraft link |
|---|---|---|---|
| Facebook Pages | App ID, App secret (secret), Page ID | [Facebook Pages](#svc-facebook) | https://demo.worldofstatecraft.org/connections/services/facebook/setup |
| Facebook Live (stream key) | Stream key (secret) | [Facebook Live](#svc-facebook_key) | https://demo.worldofstatecraft.org/connections/services/facebook_key/setup |
| Instagram | App ID, App secret (secret), Instagram account ID (optional) | [Instagram](#svc-instagram) | https://demo.worldofstatecraft.org/connections/services/instagram/setup |
| Threads | Threads app ID, Threads app secret (secret) | [Threads](#svc-threads) | https://demo.worldofstatecraft.org/connections/services/threads/setup |
| WhatsApp Business | Phone number ID, Access token (secret) | [WhatsApp Business](#svc-whatsapp) | https://demo.worldofstatecraft.org/connections/services/whatsapp/setup |

### Group B: Video

| Service | What you paste | Section | Statecraft link |
|---|---|---|---|
| YouTube Live (stream key) | Stream key (secret) | [YouTube stream key](#svc-youtube_key) | https://demo.worldofstatecraft.org/connections/services/youtube_key/setup |
| YouTube (account) | Client ID, Client secret (secret) | [YouTube account](#svc-youtube) | https://demo.worldofstatecraft.org/connections/services/youtube/setup |
| Twitch (stream key) | Stream key (secret) | [Twitch stream key](#svc-twitch_key) | https://demo.worldofstatecraft.org/connections/services/twitch_key/setup |
| Twitch (account) | Client ID, Client secret (secret) | [Twitch account](#svc-twitch) | https://demo.worldofstatecraft.org/connections/services/twitch/setup |
| Stream target (RTMP), also for TikTok live | Server address, Stream key (secret) | [Stream target](#svc-rtmp) | https://demo.worldofstatecraft.org/connections/services/rtmp/setup |
| TikTok (account) | Client key, Client secret (secret) | [TikTok account](#svc-tiktok) | https://demo.worldofstatecraft.org/connections/services/tiktok/setup |
| Your first broadcast (guide) | Nothing new | [Your first broadcast](#svc-first-broadcast) | https://demo.worldofstatecraft.org/flows/first-broadcast |

### Group C: Social

| Service | What you paste | Section | Statecraft link |
|---|---|---|---|
| X | Client ID, Client Secret (secret) | [X](#svc-x) | https://demo.worldofstatecraft.org/connections/services/x/setup |
| LinkedIn | Client ID, Client Secret (secret) | [LinkedIn](#svc-linkedin) | https://demo.worldofstatecraft.org/connections/services/linkedin/setup |
| Reddit | Client ID, Secret (secret) | [Reddit](#svc-reddit) | https://demo.worldofstatecraft.org/connections/services/reddit/setup |
| Mastodon | Address of your server, then Client key and Client secret (secret), or your access token (secret) | [Mastodon](#svc-mastodon) | https://demo.worldofstatecraft.org/connections/services/mastodon/setup |
| Bluesky | Handle, App password (secret) | [Bluesky](#svc-bluesky) | https://demo.worldofstatecraft.org/connections/services/bluesky/setup |
| Pinterest | App ID, App secret (secret) | [Pinterest](#svc-pinterest) | https://demo.worldofstatecraft.org/connections/services/pinterest/setup |
| Telegram bot | Bot token (secret) | [Telegram bot](#svc-telegram) | https://demo.worldofstatecraft.org/connections/services/telegram/setup |
| Discord webhook | Webhook address (secret) | [Discord webhook](#svc-discord_hook) | https://demo.worldofstatecraft.org/connections/services/discord_hook/setup |
| Discord bot | Bot token (secret), Channel ID | [Discord bot](#svc-discord_bot) | https://demo.worldofstatecraft.org/connections/services/discord_bot/setup |
| Discord roles for member levels (guide) | Server ID, Role ID of each level, Discord user ID of each member | [Discord roles](#svc-discord-roles) | https://demo.worldofstatecraft.org/organizations/mine |
| Discord account | Client ID, Client Secret (secret) | [Discord account](#svc-discord) | https://demo.worldofstatecraft.org/connections/services/discord/setup |

### Group D: Money and search

| Service | What you paste | Section | Statecraft link |
|---|---|---|---|
| Stripe (test mode) | Secret key `sk_test_...` (secret), Signing secret `whsec_...` (secret) | [Stripe](#svc-stripe) | https://demo.worldofstatecraft.org/connections/payments |
| PayPal (sandbox) | Client ID, Client secret (secret), Webhook ID | [PayPal](#svc-paypal) | https://demo.worldofstatecraft.org/connections/payments |
| BTCPay Server (your own server) | Server address, API key (secret), Webhook secret (secret) | [BTCPay Server](#svc-btcpay) | https://demo.worldofstatecraft.org/connections/payments |
| Mollie (Europe) | API key `test_...` (secret) | [Mollie](#svc-mollie) | https://demo.worldofstatecraft.org/connections/payments |
| Dues of members and member links | Nothing from a provider | [Dues](#svc-dues) | https://demo.worldofstatecraft.org/organizations/mine |
| Donation block of a site | Nothing from a provider | [Donation block](#svc-donation) | https://demo.worldofstatecraft.org/connections/payments |
| Google Search Console | Tag of the site, Client ID, Client secret (secret) | [Search Console](#svc-search_console) | https://demo.worldofstatecraft.org/connections/services/search_console/setup |
| Site analytics (Google Analytics) | Measurement ID `G-...` | [Site analytics](#svc-site_analytics) | https://demo.worldofstatecraft.org/connections/services/site_analytics/setup |
| TrepStar (discs and USB sticks) | API key (secret) | [TrepStar](#svc-trepstar) | https://demo.worldofstatecraft.org/connections/services/trepstar/setup |
| DocuSeal (signatures) | Address of the API, API key (secret) | [DocuSeal](#svc-docuseal) | https://demo.worldofstatecraft.org/connections/services/docuseal/setup |

### Group E: Accounts, phone, mail and models

| Service | What you paste | Section | Statecraft link |
|---|---|---|---|
| Google account | Client ID, Client secret (secret) | [Google account](#svc-google) | https://demo.worldofstatecraft.org/connections/services/google/setup |
| Microsoft account | Application (client) ID, Client secret (secret), Directory (tenant) ID for a single tenant | [Microsoft account](#svc-microsoft) | https://demo.worldofstatecraft.org/connections/services/microsoft/setup |
| Microsoft app without a person | Directory (tenant) ID, Application (client) ID, Client secret (secret) | [Microsoft app](#svc-microsoft_app) | https://demo.worldofstatecraft.org/connections/services/microsoft_app/setup |
| A second account of the same service (guide) | Nothing new | [Second account](#svc-second-account) | https://demo.worldofstatecraft.org/flows/second-account |
| Texts and calls with Twilio | Account SID, your number, Auth Token (secret) | [Twilio](#svc-texts) | https://demo.worldofstatecraft.org/connections/services/texts/setup |
| Phone through your own softphone service | Address of the service, SIP domain, Service token (secret) | [Softphone](#svc-phone) | https://demo.worldofstatecraft.org/connections/services/phone/setup |
| Mail | Mail address, password or app password (secret), IMAP and SMTP server | [Mail](#svc-mail) | https://demo.worldofstatecraft.org/workspace/inbox#mbx-h |
| Assistant model with a key | Endpoint, Model name, API key (secret) | [Assistant model](#svc-model) | https://demo.worldofstatecraft.org/connections/services/model/setup |
| Local model with Ollama | Endpoint, Model name | [Local model](#svc-local_model) | https://demo.worldofstatecraft.org/connections/services/local_model/setup |
| Speech to text account | Endpoint, Model name, API key (secret) | [Speech to text](#svc-speech_to_text) | https://demo.worldofstatecraft.org/connections/services/speech_to_text/setup |
| Translation account (DeepL) | Address, API key (secret) | [Translation](#svc-translation) | https://demo.worldofstatecraft.org/connections/services/translation/setup |

### Group F: Home and network

| Service | What you paste | Section | Statecraft link |
|---|---|---|---|
| Home Assistant | Address, Long-lived access token (secret) | [Home Assistant](#svc-home_assistant) | https://demo.worldofstatecraft.org/connections/services/home_assistant/setup |
| Zabbix | Address, API token (secret) | [Zabbix](#svc-zabbix) | https://demo.worldofstatecraft.org/connections/services/zabbix/setup |
| UniFi | Address of the controller, Site name, then account name and password (secret) or API key (secret) | [UniFi](#svc-unifi) | https://demo.worldofstatecraft.org/connections/services/unifi/setup |
| Network device (SNMP) | Address of the device, Community word (secret) | [SNMP](#svc-snmp) | https://demo.worldofstatecraft.org/connections/services/snmp/setup |
| Cloudflare DNS key for a domain | Domain, API token (secret), Zone ID on the page path | [Cloudflare DNS key](#svc-cloudflare-dns) | https://demo.worldofstatecraft.org/flows/box-certificates |
| Certificate service of the box | Contact e-mail address, domain | [Certificate service](#svc-box-certificates) | https://demo.worldofstatecraft.org/flows/box-certificates |
| Cloudflare Tunnel | Name of the box, Tunnel token or the whole command (secret) | [Cloudflare Tunnel](#svc-tunnel) | https://demo.worldofstatecraft.org/flows/reach-box |
| Cloudflare as a connected service | Domain, API token (secret) | [Cloudflare service](#svc-cloudflare) | https://demo.worldofstatecraft.org/connections/services/cloudflare/setup |
| Your own domain | Nothing. Statecraft gives records that you copy to the provider | [Your own domain](#svc-own-domain) | https://demo.worldofstatecraft.org/flows/own-domain |
| Sonos | Address of the device | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/sonos/setup |
| Kodi | Address, Port, web user name, web password (secret) | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/kodi/setup |
| LG television | Address of the television | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/lg_webos/setup |
| Roku | Address of the device | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/roku/setup |
| Shelly | Address of the device, Switch number | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/shelly/setup |
| Tasmota | Address of the device | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/tasmota/setup |
| WLED | Address of the device | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/wled/setup |
| Denon or Marantz | Address of the device, Port | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/denon/setup |
| Yamaha MusicCast | Address of the device | [Devices](#svc-devices) | https://demo.worldofstatecraft.org/connections/services/musiccast/setup |
| Philips Hue bridge | Address of the bridge, the long key text (secret), ID of a light group | [Philips Hue](#svc-hue) | https://demo.worldofstatecraft.org/connections/services/hue/setup |
| Network speaker or TV (UPnP) | Address, Port, three paths | [UPnP](#svc-upnp_renderer) | https://demo.worldofstatecraft.org/connections/services/upnp_renderer/setup |
| OBS Studio | Port, Server password (secret) | [OBS Studio](#svc-obs) | https://demo.worldofstatecraft.org/connections/services/obs/setup |
| n8n | Address, API key (secret) | [n8n](#svc-n8n) | https://demo.worldofstatecraft.org/connections/services/n8n/setup |
| Web service (password) | Address, user name, password (secret) | [Web service](#svc-http) | https://demo.worldofstatecraft.org/connections/services/http_basic/setup |
| Web service (header) | Address, header name, header value (secret) | [Web service](#svc-http) | https://demo.worldofstatecraft.org/connections/services/http_header/setup |
| Address lookup (geocoder) | Address of the lookup service, key only for a paid service (secret) | [Address lookup](#svc-geocoder) | https://demo.worldofstatecraft.org/connections/services/geocoder/setup |
| TMDB film and show details | API Read Access Token (secret) | [TMDB](#svc-tmdb) | https://demo.worldofstatecraft.org/connections/services/tmdb/setup |
| Media library | Path of the folder as the app sees it | [Media library](#svc-media) | https://demo.worldofstatecraft.org/connections/services/media/setup |

---

<a id="where-things-are"></a>

## Where things are in Statecraft

Statecraft has three places for a connection. A connection for yourself and a connection for an organization are separate. An account that you save for yourself does not show for the organization. You do not need both.

| Place | Address | Use it to |
|---|---|---|
| 1. The setup page of a service | `https://demo.worldofstatecraft.org/connections/services/<id>/setup` | Connect a service for yourself, step by step. Start here. |
| 2. The page **Connected services** | https://demo.worldofstatecraft.org/connections/services | See your accounts, change a value, test, run an action ("Try it"), add a second account. |
| 3. The section **Accounts and payments** of an organization | https://demo.worldofstatecraft.org/organizations/mine , then the organization | Connect an account in the name of an organization. |

### Part 1. The setup page of a service (for yourself)

Each service section gives its full link. The page title is **Set up** and the name of the service.

1. The page lists the steps by name. On a phone the list is at the top. One step is open at a time. The open step is a card. Above its title is a line such as **Step 2 of 7**. Press a step name to go back to that step.
2. The first step is **Who will own it**. It shows large buttons. Press the button with your own name. Under your name are the words **Me** and **Saved here as your own connection.** For Zabbix, UniFi, SNMP and Address lookup, press **This box**. Only the owner of the box can press it.
3. The buttons at the bottom of each step are **Back** and **I did this, next**.
4. On the steps **Enter the values**, **Sign in** and **Check the connection**, the second button says **Skip this step** until the step is done. Do not press it. Use the button of the step: **Save**, **Sign in to (service)** or **Check**.
5. The steps **Before you start** and **Make an app** can show two links: **Open the (name) console** and **Open the guide of the provider**. Each opens the provider page in a new tab.
6. For a service with a sign-in, the step **Make an app** shows two boxes, each with a **Copy** button: **Return address (redirect address)** and **Permissions (scopes)**.
7. The step **Enter the values** has the boxes. Fill them in from top to bottom. A note under each box says where the value is. The box of a secret says **Paste the key here**. Press **Save**. The page says **Saved.** and opens the next step.
8. **Where the sign-in button is:** in the step **Sign in**. The button is **Sign in to** and the name of the service. The provider opens in the same tab. After you allow the access you come back to this page.
9. **Where a connected account shows:** after the first **Save**, a card named **The connection** is at the top of the page. It shows **Owner**, **Signed in** and **Last check**. Its buttons are **Check again**, **Sign in again** (only for a service with a sign-in) and **Disconnect**.
10. The step **Check the connection** has the button **Check**. The answer shows in a box under the button. Success starts with **It works.** A fault starts with **It does not work yet.** The line **What the service said** gives the detail.
11. The last step is **What works now**. Its button is **Done, back to Accounts and keys**.

**To change a value later, for example a Page ID:** open the same setup link again. Press the step name **Enter the values** in the list of steps. Fill in the box. Leave the secret box empty. It shows **A key is stored. Leave this box empty to keep it.** Press **Save**. You do not sign in again.

**The setup page has no action buttons.** An action such as **Pages I manage** is only on the page **Connected services**. See part 2.

### Part 2. The page Connected services (for yourself)

Address: https://demo.worldofstatecraft.org/connections/services . The page title is **Connected services**.

1. The box **Find a service** is at the top. Type a name, for example YouTube.
2. The card **Your accounts** lists each service that you saved. Each row shows a state: **Connected**, **Sign-in needed** or **Needs attention**. A service that you did not save shows **Not set up**.
3. Press **Manage** at the right of a row. A service that you did not save has the button **Connect**. The service opens as a card at the top of the page.
4. You can open one service directly: `https://demo.worldofstatecraft.org/connections/services?open=<id>` . Example: https://demo.worldofstatecraft.org/connections/services?open=facebook
5. The open card has numbered parts, in this order:
   - **Create an app at (service)** or **Get your key from (service)**.
   - **Enter the details here**. The first box is **Name of this account**. The other boxes are the same as on the setup page. The button is **Save**. A setting such as a Page ID is changed here too.
   - **Sign in to (service)**, only for a service with a sign-in. The button is **Sign in to (service)**. After a sign-in it says **Connect again**.
   - **Check that it works**. The button is **Test connection**. Under it is the closed line **Try it**.
6. Below the numbered parts is the heading **Your accounts of (service)**, with the box **Add another account. Give it a name.** and the button **Add account**.

One check has three names: **Check** on the setup page, **Test connection** on this page and **Test the account** on the organization page.

#### Where you run an action ("Try it")

The guided setup has no action buttons and no link to them. The actions are on another page.

1. Open https://demo.worldofstatecraft.org/connections/services
2. Find the card **Your accounts**. It lists each service that you saved. Find the service. Press **Manage** at the right of its row. The service opens as a card at the top of the page.
3. In that card, go down to the last numbered part: **Check that it works**. The button **Test connection** is there.
4. Below **Test connection** are the words **Try it**. Press them. They open a list of actions.
5. Fill in the box of the action, when it has one. Press the button with the name of the action.
6. The answer shows below the last action in the same list. It shows the name of the action and **The service did it** or **The service said no**. Press **Show what the service answered** to read all of it.

You can also open one service directly: `https://demo.worldofstatecraft.org/connections/services?open=<id>`

The cards of SNMP and OBS do not have the part **Check that it works**. They have no **Test connection** and no **Try it**.

#### A second device of the same kind

The guided setup changes the first device. It does not add a second one.

1. Open https://demo.worldofstatecraft.org/connections/services and press **Manage** at the first device.
2. Go down, below the numbered parts, to the heading **Your accounts of** and the name of the service.
3. In the box **Add another account. Give it a name.** type a name, for example Kitchen.
4. Press **Add account**. The new one opens at the top. It has the address of the first device in it. The note on the page says "You only sign in with the other account." That note is wrong for a device. Go to step 5.
5. In the part **Enter the details here**, change the address. Press **Save**. Then press **Test connection**.

The assistant finds a device by its name. The box for the name is **Name of this account**. It is the first box in **Enter the details here**.

Caution: for a second Home Assistant, Zabbix, n8n or media folder, **Test connection** is not reliable. See "Faults found in the app", H2.

#### Messages of the check

The check shows **It works.** or **It does not work yet.**, then one of these lines, then **What the service said** with the words of the service.

| Message | What to do |
|---|---|
| **The service did not answer.** | Make sure the device is on. Check the address and the port. Make sure the box is on the same network. |
| **The address is not allowed or is not written right.** | Start a web address with http:// or https://. For a box named "Address of the device", type numbers only. |
| **The service answered, but it refused the key or the password.** | Make a new key. Paste it. Press **Save**. Press **Check**. |
| **The service answered, but it does not know that path.** | Check the address and any path. |
| **Nothing is saved yet.** | Go back to **Enter the values**. Press **Save**. |

### Part 3. The section Accounts and payments of an organization

**How to open it**

1. Open https://demo.worldofstatecraft.org/organizations/mine .
2. Press the row with the name of the organization. The page of the organization opens.
3. The links under the name of the organization are, in this order: **Overview**, **Members**, **Work**, **Board & elections**, **Finances**, **Worker representation**, **Ownership changes**, **Accounts and payments**, **Meetings and motions**. Press **Accounts and payments**.
4. The address now ends with `?section=accounts`. The address form is `https://demo.worldofstatecraft.org/organizations/<code>?section=accounts` . If you do not find the section name, add `?section=accounts` to the end of the address of the organization page.
5. A common good corporation does not show this section.
6. The section has several cards. The first cards are for the things that the organization owns. Go down to the card **Outside accounts of the organization**.

**Where a connected account shows**

The top of the card **Outside accounts of the organization** lists the accounts. With no account the card says **The organization has no outside accounts yet.** Each account shows:

- Its name, and **Signed in by (name) on (date)** or **Not signed in yet**.
- The line **Allowed:** with the uses.
- The buttons **Test the account** (only after a sign-in), **Sign in to the account** or **Sign in again**, **Show who used it** and **Remove**.
- The ticks **What the account may be used for** with the button **Save the uses**.

**How to add an account**

Below the list is the form **Connect an account for the organization**. Only an officer sees it: the agent of the organization, or a member who holds the credentials task. Other members see the list only. The form shows, in this order:

1. **Service**. Choose the service first. The other boxes show after that.
2. A line about the service.
3. For a service with a sign-in: the line **At the provider, register this return address:** with the address. It has no **Copy** button. It is the same address as on the personal path.
4. **Name of the account**. For example: Main channel.
5. The boxes of the service, for example **Client ID of your app** and **Page ID**.
6. The secret box.
7. **What the account may be used for**. There are five ticks: **Read the account**, **Publish posts**, **Upload media**, **Stream live**, **Give and take roles**. **Choose the Service first, then look at the ticks.** When you change the service, the ticks of the service before can stay. **Test the account** needs the tick **Read the account**.
8. **Where the sign-in button is:** the button at the end of the form. For a service with a sign-in it is **Add and sign in**. The provider opens. After you allow the access you come back to Statecraft.

After the sign-in you land on **Overview** of the organization, not on the accounts. A line at the top says **The account is connected for the organization.** Press **Accounts and payments** again to see the account. To sign in again later, press **Sign in again** at the account in the list.

**Where the settings of an account are changed, for example a Page ID**

They cannot be changed. For an organization account, the page changes only the ticks under **What the account may be used for**. No box and no button changes the Page ID, the Instagram account ID or another value after the account is added. This is a fault. See "Faults found in the app".

Do this:

1. Fill in every value when you add the account. Find the Page ID at Facebook first. See "Find your Page ID" in group A.
2. If the account is there with a wrong or empty value: press **Remove** at that account and confirm. Add the account again with the value.

**What an organization account cannot do on this page**

- It has no **Try it** and no action button. "Pages I manage", "My channel" and the other actions run only on your own card on the page **Connected services** (part 2).
- An account that was added with a key (stream key, Telegram bot, Discord bot, Discord webhook, Mastodon access token) has no **Test the account** button.
- Stripe and PayPal are not here. They are on the page **Payments**, https://demo.worldofstatecraft.org/connections/payments .
- WhatsApp, Bluesky and all services of group F (home and network) are not offered to an organization.

---

## Group A: Meta (Facebook Pages, Facebook Live key, Instagram, Threads, WhatsApp)

Section numbers in this group count inside this group.

Checked on 2026-12-23. The Statecraft labels were read from the code. The Meta pages were read through a tool that gives a summary of each page. No Meta screen behind a sign-in was opened. A name or address that no public Meta page confirms has "(not confirmed)" after it.

**Read this first**

- "Pages I manage" is a button on one page only: your personal **Connected services** page, https://demo.worldofstatecraft.org/connections/services?open=facebook . It is not in the setup guide. It is not on the organization page. The exact place is in "Facebook Pages", part 5a.
- You do not need that button. Facebook shows the Page ID itself. See "Find your Page ID" below.
- For an organization, type the Page ID **when you add the account**. The organization page has no way to add it later.
- An organization sign-in to Facebook Pages, Instagram or Threads can stop after a short time. Meta says a first Threads token lasts 1 hour and a first Facebook token lasts hours. Only the personal path asks Meta for the 60-day access. Until this is repaired, use the personal path for planned posts.
- A secret: paste it yourself. The assistant never reads it.

### Your Meta app: what is done, what is left

App: **Statecraft**. App ID: **2657433981424195**. Business portfolio: **Cosmopolitan Party**.
The "Done" lines come from your own report. They were not checked at Meta.

| Service | Done | Left |
|---|---|---|
| Facebook Pages | App made. Use cases Page and Live Video. Four permissions added. Return address saved. | Page ID in Statecraft. See also Facebook Pages, part 8, first line. |
| Facebook Live stream key | Needs no app. | Copy the key. Paste it. |
| Instagram | Use case added. Return address saved. | Check that `instagram_basic` and `instagram_content_publish` are added. Connect in Statecraft. |
| Threads | Use case added. | Save the return address. Copy the Threads app ID and secret. Add yourself as a Threads tester. Connect. |
| WhatsApp | Use case added. | Phone number ID and access token. Connect. |

### Find your Page ID (at Facebook, on a computer)

Official page: https://www.facebook.com/help/1503421039731588 ("How to find your Facebook Page ID")

1. Open https://www.facebook.com and sign in.
2. Click your profile picture, top right.
3. Click **See all profiles**. Choose your Page.
4. Open your Page from the left menu.
5. Click the name of the Page, below the cover photo.
6. Click **Transparency and privacy policy**. The **Page ID** is there.
7. Copy the number. It is not a secret.

Do not use the business portfolio ID or the App ID. They are different numbers.

The pages of Statecraft are described one time, in ["Where things are in Statecraft"](#where-things-are) near the top of this document.

---

<a id="svc-facebook"></a>

### 1. Facebook Pages

#### 1. What it gives you
Statecraft lists your Pages, publishes approved posts to one Page, and sends a live room to one Page. Work rows: W-0643 (posts), W-0543 (streaming), W-0641 (organization accounts).

#### 2. What you need
- A Facebook account that manages the Page.
- A role on the Meta app Statecraft (you made it, so you have one).
- For live video: the account is at least 60 days old, and the Page has at least 100 followers. Source: https://developers.facebook.com/documentation/live-video-api/getting-started

#### 3. At Meta
Meta guide: https://developers.facebook.com/documentation/pages-api/create-an-app ("Create an app for the Pages API")

1. Open https://developers.facebook.com/apps and sign in. Open **Statecraft**.
2. In the left menu open **App settings**, then **Basic** (menu path not confirmed on a public page).
3. Copy the **App ID**. It is 2657433981424195.
4. At **App secret**, press **Show** (name not confirmed). Copy the secret.
5. In the left menu click **Dashboard**. Choose **Customize the Manage everything on your Page use case**.
6. Look for these permissions: `pages_show_list`, `pages_read_engagement`, `pages_manage_posts`, `publish_video`. Click **Add** beside each one that is missing. If `publish_video` is not there, look in the Live Video use case (place not confirmed).
7. In the left menu click **Facebook Login for Business**, then **Settings**.
8. Add the address of part 6 as a redirect URI. The Meta guide says: add your Redirect URI and click **Check URI**. The box is named **Valid OAuth Redirect URIs** (name not confirmed). Click **Save changes**.

#### 4. The values to carry
| Value | Secret? | Where it is |
|---|---|---|
| App ID | No | App settings, Basic |
| App secret | **Yes. Paste it yourself; the assistant never reads it.** | App settings, Basic |
| Page ID | No | "Find your Page ID" above |

#### 5a. In Statecraft, for yourself
1. Open https://demo.worldofstatecraft.org/connections/services/facebook/setup
2. Step **Who will own it**: choose your own name. Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Make an app at Meta**: this step shows the **Return address (redirect address)** with a Copy button, and the **Permissions (scopes)**. The app is made. Press **I did this, next**.
5. Step **Enter the values**. The boxes are in this order:
   - **Client ID of your app**: paste the App ID.
   - **App secret of your Meta app**: paste the App secret.
   - **Page ID to go live on (run 'Pages I manage' after sign-in to see your Page IDs)**: paste the Page ID from Facebook. Do not leave it empty. Posts need it too.
6. Press **Save**, below the boxes. The page says **Saved.** and opens the next step.
7. Step **Sign in**: press **Sign in to Facebook Pages**. Facebook opens in the same tab. Choose your Page and allow every permission.
8. You come back to the guide. At the top the page says **The account is connected.**

**Page ID box still empty?** Open the same link. Press the step name **Enter the values** in the list of steps. Fill in the Page ID. Leave the secret box empty: it shows **A key is stored. Leave this box empty to keep it.** Press **Save**. You do not sign in again.

**Where "Pages I manage" is (you can skip this):**
1. Sign in at Facebook first (step 7 above). The button does not work before that.
2. Open https://demo.worldofstatecraft.org/connections/services?open=facebook
3. The card **Facebook Pages** is open at the top of the page. It has four numbered steps: **Create an app at Facebook Pages**, **Enter the details here**, **Sign in to Facebook Pages**, **Check that it works**.
4. Go to the last step, **Check that it works**. Under the button **Test connection** is a closed line named **Try it**. Press **Try it**. It opens.
5. Press the button **Pages I manage**. Do not press **Start a live video on a Page**: that one changes something at Facebook.
6. The result shows below the buttons: the words **Pages I manage** and **The service did it**. Press **Show what the service answered**.
7. The answer is raw text. Each Page has a `name` and an `id`. The `id` is the Page ID.
8. To use it: on the same card, in step **Enter the details here**, put the number in the Page ID box and press **Save**.
9. If the answer is `"data": []`, Meta gave no Pages. See part 8.

#### 5b. In Statecraft, for an organization
1. Open the form **Connect an account for the organization**. The way there is in "Where things are in Statecraft", part 3.
2. **Service**: choose **Facebook Pages**.
3. The line **At the provider, register this return address:** shows the address of part 6. It has no Copy button. It is the same address as on the personal path.
4. **Name of the account**: for example `Main Page`.
5. **Client ID of your app**: the App ID.
6. **Page ID to go live on (run 'Pages I manage' after sign-in to see your Page IDs)**: the Page ID from Facebook. **Fill it in now.** This page has no "Pages I manage" button, and you cannot add the number later.
7. **App secret of your Meta app**: the App secret.
8. **What the account may be used for**: leave **Read the account**, **Publish posts**, **Upload media** and **Stream live** on.
9. Press **Add and sign in**. Facebook opens. Choose the Page and allow every permission.
10. You come back to the first view of the organization, not to the accounts. A line at the top says **The account is connected for the organization.** Open **Accounts and payments** again to see the account.

**Already connected without a Page ID?** You cannot add it to that account. Press **Remove** at that account and confirm. Then do steps 2 to 9 again with the Page ID.

#### 6. Return address
```
https://demo.worldofstatecraft.org/connections/services/facebook/oauth/callback
```
The same address serves the personal path and the organization path.

#### 7. Check that it works
- Personal: in the guide, open the step **Check the connection**. Press **Check**. Success: **It works. The service answered.**
- Organization: at the account in the list, press **Test the account**. The button shows only after sign-in. Success: **Main Page answered.** (with the name you gave)
- These checks test the sign-in only. They do not test the Page ID.
- To test the Page ID, send one post: open https://demo.worldofstatecraft.org/workspace/posts , write a text under **New post**, choose the account at **Account to post to**, press **Save the draft**, then **Approve**. **This publishes a real post on your Page.**

#### 8. Common errors
- **"Pages I manage" shows an empty list.** From version 17, Meta leaves out Pages that are linked to a business account, unless the person gave `business_management` to the app. Your Page may be in the portfolio Cosmopolitan Party. Meta adds `business_management` to the app itself, but the Statecraft sign-in does not ask for it. Take the Page ID from Facebook and type it. Source: https://developers.facebook.com/docs/graph-api/changelog/version17.0/ . The effect on your account was not tested.
- **Choose the Page to post to: enter its Page ID on the connections page.** The Page ID is empty. Fill it in.
- **The account does not manage this Page, or it lacks the permission to post on it.** Check the number. Sign in again, choose the Page and allow every permission.
- **... refused a value of the post. Check the Page ID or account ID on the connections page.** The number is wrong. Copy the Page ID again.
- **The provider refused the request.** The App ID, the App secret or the return address is wrong.
- **The provider did not approve the connection.** You pressed Cancel at Facebook, or Meta refused. The personal path adds the reason Meta gave. The organization path does not.
- **The sign-in at the provider did not match this request. Start again.** On the organization path, more than 10 minutes passed. Press the sign-in button again.
- **The provider ended the sign-in. An officer connects the account again.** The organization access ran out. Press **Sign in again** at the account.

---

<a id="svc-facebook_key"></a>

### 2. Facebook Live (stream key)

#### 1. What it gives you
A live room goes to your Facebook profile or Page with one key. No Meta app is needed. Work row: W-0543.

#### 2. What you need
- A computer.
- A Facebook account at least 60 days old. A Page or a professional profile needs at least 100 followers.

#### 3. At Facebook
Official page: https://www.facebook.com/help/587160588142067 ("How to go live on Facebook using streaming software")
1. Open https://www.facebook.com/live/create
2. In the left menu click **Choose where to post**. Choose your Page.
3. Click **Go live**.
4. Under **Select a video source** choose **Streaming software**.
5. In **Advanced Settings** turn on **Persistent stream key**. Then you can use the same key again.
6. Copy the **Stream key**. You do not need the **Server URL**: Statecraft knows it.
7. Keep this page open when you plan to go live.

#### 4. The values to carry
| Value | Secret? | Where it is |
|---|---|---|
| Stream key | **Yes. Paste it yourself; the assistant never reads it.** | The page of step 6 |

#### 5a. In Statecraft, for yourself
1. Open https://demo.worldofstatecraft.org/connections/services/facebook_key/setup
2. Step **Who will own it**: choose your own name. Press **I did this, next**.
3. Steps **Before you start** and **Find your stream key**: press **I did this, next**.
4. Step **Enter the values**: there is one box, **Stream key from Facebook Live Producer**. Paste the key. Press **Save**.

#### 5b. In Statecraft, for an organization
1. Open the form **Connect an account for the organization** (see "Where things are in Statecraft", part 3).
2. **Service**: choose **Facebook Live (stream key)**. It is near the end of the list.
3. The page says: **This service uses a key or a bot token, not a sign-in. Paste it below. After you save, nobody can read it again on this page.**
4. **Name of the account**: for example `Facebook Live`.
5. **Stream key from Facebook Live Producer**: paste the key.
6. **What the account may be used for**: **Stream live** is on.
7. Press **Add the account**. There is no sign-in. The page says **The account is added. Its key is kept for the organization and is not shown again.**

#### 6. Return address
None. This service has no sign-in.

#### 7. Check that it works
A key has no test without a stream. In the personal guide, the step **Check the connection** and its **Check** button answer: **The key is saved. A stream key has no test without a stream...** The organization account has no test button. The first broadcast is the test:
1. In Statecraft open a live room and join the call.
2. Press **Broadcast this room**. Under **Where does it go?** tick the Facebook account. Press **Go live**.
3. Go back to the Facebook page of part 3. Wait for the picture.
4. Fill in **Add post details**. Click **Go live now**. **Now the video is public.** Facebook shows nothing to the public before this click.

#### 8. Common errors
- **The server address or the stream key is not written right. Copy both again from the service.** Copy the key again, with no spaces.
- **Facebook shows no picture.** The Facebook help page says: check the URL and the key again.

---

<a id="svc-instagram"></a>

### 3. Instagram

#### 1. What it gives you
Statecraft publishes approved pictures and videos to your Instagram professional account. Work row: W-0643.

#### 2. What you need
- An Instagram **professional** account (business or creator). In the Instagram app: your profile, the menu, **Settings and privacy**, **Account type and tools**, **Switch to professional account**. Source: https://business.instagram.com/getting-started
- That account linked to your Facebook Page. To link: https://www.facebook.com/help/1148909221857370
- The Meta app Statecraft.
- At least one picture or video in each post.
- Statecraft must be reachable from the internet: Instagram fetches the files from the box.

#### 3. At Meta
**Link Instagram to the Page (on a computer):**
1. Open https://www.facebook.com . Click your profile photo, top right, then **See all profiles**. Choose the Page.
2. Click the profile picture of the Page, top right.
3. Open **Settings & privacy**, then **Settings**.
4. Under **Permissions** open **Linked accounts**. Click **Instagram**.
5. Click **Connect account** and follow the screens.

**Prepare the app:**
Meta guide: https://developers.facebook.com/documentation/development/create-an-app/instagram-use-case ("Customize the Instagram use case")
1. Open https://developers.facebook.com/apps and open **Statecraft**.
2. Click **Dashboard** in the left menu. Choose **Customize the Manage messaging and content on Instagram use case**.
3. Choose **API setup with Facebook Login**. Do not choose "API setup with Instagram Login": Statecraft does not use it.
4. For content, click **Add all required permissions**.
5. Click **Permissions and features** in the left menu. Check that these are there: `instagram_basic`, `instagram_content_publish`, `pages_show_list`, `pages_read_engagement`. The Meta guide writes the second one as `instagram_content_publishing`.
6. Click **Facebook Login for Business**, then **Settings**. Check that the address of part 6 is a redirect URI there. Click **Save changes**.

#### 4. The values to carry
| Value | Secret? | Where it is |
|---|---|---|
| App ID | No | App settings, Basic. The same as for Facebook Pages. |
| App secret | **Yes. Paste it yourself; the assistant never reads it.** | App settings, Basic. Do not use the "Instagram app secret". |
| Instagram account ID | No | Not needed when one Instagram account is linked. |

#### 5a. In Statecraft, for yourself
1. Open https://demo.worldofstatecraft.org/connections/services/instagram/setup
2. Step **Who will own it**: choose your own name. Press **I did this, next**.
3. Steps **Before you start** and **Make an app at Meta**: press **I did this, next**.
4. Step **Enter the values**, in this order:
   - **Client ID of your app**: the App ID.
   - **App secret of your Meta app**: the App secret.
   - **Instagram account ID (leave empty to use the first account linked to your Pages)**: leave it empty.
5. Press **Save**.
6. Step **Sign in**: press **Sign in to Instagram**. A **Facebook** sign-in opens. This is correct. Choose the Page and the Instagram account. Allow every permission.
7. You come back to the guide. The page says **The account is connected.**

**To find the Instagram account ID (only with several accounts):**
1. Open https://demo.worldofstatecraft.org/connections/services?open=instagram
2. The card **Instagram** is open at the top. Go to its last step, **Check that it works**. Press **Try it**, then **Instagram accounts on my Pages**.
3. Press **Show what the service answered**. Copy the `id` that stands under `instagram_business_account`. The other `id` is the Page.
4. Put it in the box in step **Enter the details here** on the same card. Press **Save**.

#### 5b. In Statecraft, for an organization
1. Open the form **Connect an account for the organization** (see "Where things are in Statecraft", part 3).
2. **Service**: choose **Instagram**.
3. **Name of the account**: for example `Instagram`.
4. **Client ID of your app**: the App ID.
5. **Instagram account ID (leave empty to use the first account linked to your Pages)**: leave it empty. You cannot add it later.
6. **App secret of your Meta app**: the App secret.
7. Press **Add and sign in**. Allow every permission at Facebook.
8. You come back to the first view of the organization. Open **Accounts and payments** to see the account.

#### 6. Return address
```
https://demo.worldofstatecraft.org/connections/services/instagram/oauth/callback
```

#### 7. Check that it works
- Personal: step **Check the connection**, press **Check**. Success: **It works. The service answered.**
- Organization: press **Test the account**. Success: the name of the account, then **answered.**
- These checks test the Facebook sign-in only. "Instagram accounts on my Pages" (part 5a) shows if the Instagram account is found.

#### 8. Common errors
- **No Instagram professional account is linked to a Page of this account. Link one at Meta, or enter its ID on the connections page.** Link the account (part 3). If it is linked, the Page can be hidden because it is in a business portfolio. See Facebook Pages, part 8.
- **An Instagram post needs at least one picture or video.** Add a file.
- **Instagram could not use one of the files. Check its format and size.** Use a different file.
- **The provider ended the sign-in. An officer connects the account again.** Press **Sign in again** at the account.

---

<a id="svc-threads"></a>

### 4. Threads

#### 1. What it gives you
Statecraft reads your Threads profile and publishes approved posts. Work row: W-0643.

#### 2. What you need
- A Threads profile.
- The Meta app Statecraft with the Threads use case (added).
- Your Threads profile as a tester of the app, while the app is not published.

#### 3. At Meta
Meta guides: https://developers.facebook.com/documentation/development/create-an-app/threads-use-case and https://developers.facebook.com/documentation/threads/get-started
1. Open https://developers.facebook.com/apps and open **Statecraft**.
2. Click **Use cases** in the left menu. Click the Threads use case.
3. Click **Add** at `threads_basic` and at `threads_content_publish`.
4. Click **Settings** in the left menu.
5. Copy the **Threads app ID** and the **Threads app secret**. They are **not** 2657433981424195 and its secret.
6. Under **Client OAuth Settings**, add the return address of part 6 to the valid OAuth redirect URIs.
7. The page also has **Deauthorize callback URL** and **Data Deletion Requests URL**. Statecraft has no address for these two. If Meta does not save without them, stop and tell the desk.
8. Click **Save**.
9. Click **Add or Remove Threads Test Users**. The page changes to **App roles**, **Roles**. Click **Add People**, choose **Threads Tester**, and enter your Threads name.
10. Open https://www.threads.com/settings/account with your Threads profile. Open **Website permissions**. Accept the invitation. It is in a tab for invitations (tab name not confirmed).

#### 4. The values to carry
| Value | Secret? | Where it is |
|---|---|---|
| Threads app ID | No | Threads use case, Settings |
| Threads app secret | **Yes. Paste it yourself; the assistant never reads it.** | Threads use case, Settings |

#### 5a. In Statecraft, for yourself
1. Open https://demo.worldofstatecraft.org/connections/services/threads/setup
2. Step **Who will own it**: choose your own name. Press **I did this, next**.
3. Steps **Before you start** and **Make an app at Meta**: press **I did this, next**.
4. Step **Enter the values**, in this order:
   - **Client ID of your app**: the **Threads app ID**.
   - **App secret of your Threads app**: the **Threads app secret**.
5. Press **Save**.
6. Step **Sign in**: press **Sign in to Threads**. Allow every permission.
7. You come back to the guide. The page says **The account is connected.**

#### 5b. In Statecraft, for an organization
1. Open the form **Connect an account for the organization** (see "Where things are in Statecraft", part 3).
2. **Service**: choose **Threads**.
3. **Name of the account**: for example `Threads`.
4. **Client ID of your app**: the **Threads app ID**. The form has no note under this box.
5. **App secret of your Threads app**: the **Threads app secret**.
6. Press **Add and sign in**. Allow every permission.
7. You come back to the first view of the organization. Open **Accounts and payments**.

This organization access lasts about one hour. See "Read this first".

#### 6. Return address
```
https://demo.worldofstatecraft.org/connections/services/threads/oauth/callback
```

#### 7. Check that it works
- Personal: step **Check the connection**, press **Check**. Success: **It works. The service answered.**
- To see which profile it is: open https://demo.worldofstatecraft.org/connections/services?open=threads . In the open card **Threads**, last step **Check that it works**, press **Try it**, then **My profile**, then **Show what the service answered**. Your `username` is there.
- Organization: press **Test the account**. Success: the name of the account, then **answered.**

#### 8. Common errors
- **The provider refused the request.** Check that the Threads app ID and the Threads app secret are in the boxes, not the App ID of Facebook.
- **The provider did not approve the connection.** Meta refused the sign-in. Check that the return address at Meta is the same as in part 6, letter for letter. Check that you accepted the tester invitation.
- **A Threads post needs a text or a file.** Write a text or add a file.
- **The provider ended the sign-in. An officer connects the account again.** Press **Sign in again** at the account.

---

<a id="svc-whatsapp"></a>

### 5. WhatsApp Business

#### 1. What it gives you
The assistant sends a text from your WhatsApp Business number after you approve it. It does not receive messages.

#### 2. What you need
- The Meta app Statecraft with the WhatsApp use case (added).
- A WhatsApp Business account. Meta makes one in the steps below.
- Full control of the business portfolio Cosmopolitan Party, to make a lasting token.

#### 3. At Meta
Meta guide: https://developers.facebook.com/documentation/business-messaging/whatsapp/get-started ("WhatsApp Cloud API Get Started")

**The phone number ID:**
1. Open https://developers.facebook.com/apps and open **Statecraft**. Open the WhatsApp use case. Click **Start using the API**. Go to **API Setup**.
2. Connect the app to your WhatsApp Business account when Meta asks. The Meta guide names it "Messaging account".
3. In the **From** list, choose your number or add a new one. Meta also gives a test number.
4. Copy the phone number ID that the page shows for that number (label not confirmed; the Meta guide calls it "test phone number ID"). It is not the telephone number.

A number of your own must also be registered for the Cloud API. Meta says this is possible only through its API, not on a Meta page. Statecraft has no button for that. See https://developers.facebook.com/documentation/business-messaging/whatsapp/business-phone-numbers/registration . Until then, use the test number.

**The access token:**
1. **Generate access token** on the API Setup page gives a temporary token. Use it for a first test only.
2. For lasting use open Business Settings of the portfolio **Cosmopolitan Party**: https://business.facebook.com/latest/settings (address not confirmed).
3. Click **System users** in the side menu. Click **Add+**, top right. Give it a name.
4. Choose the system user. Click **Assign Assets**.
5. Choose the app Statecraft. Under **Full control** turn on **Manage app**.
6. Choose your WhatsApp account. Under **Full control** turn on **Manage WhatsApp Business accounts**. Click **Assign assets**.
7. Click **Generate token**. Choose the app Statecraft.
8. Choose how long the token lasts. The Meta guide names 60 days. Write the end date in your calendar.
9. Choose `business_management`, `whatsapp_business_management` and `whatsapp_business_messaging`.
10. Generate the token. Copy it now.

#### 4. The values to carry
| Value | Secret? | Where it is |
|---|---|---|
| Phone number ID | No | API Setup |
| Access token | **Yes. Paste it yourself; the assistant never reads it.** | The window after **Generate token** |

#### 5a. In Statecraft, for yourself
1. Open https://demo.worldofstatecraft.org/connections/services/whatsapp/setup
2. Step **Who will own it**: choose your own name. Press **I did this, next**.
3. Steps **Before you start** and **Find your number and a token**: press **I did this, next**.
4. Step **Enter the values**, in this order:
   - **Phone number ID**: the ID, not the telephone number.
   - **Access token**: the token.
5. Press **Save**. There is no sign-in.

#### 5b. In Statecraft, for an organization
Not possible today. WhatsApp is not in the **Service** list of the organization page. Use the personal path.

#### 6. Return address
None. This service has no sign-in in Statecraft.

#### 7. Check that it works
1. In the guide, open the step **Check the connection**. Press **Check**. Success: **It works. The service answered.**
2. To test a message: from your own phone, send a WhatsApp message to the business number first. Then ask the assistant to send a WhatsApp text to your number, with the country code. Approve the card. Success: **Sent on WhatsApp.**

#### 8. Common errors
- **The service answered, but it refused the key or the password. Make a new key at the service, paste it again, and press Save.** The token ended or is wrong. Make a new one. Paste it. Press **Save**.
- **The messaging service refused the message. Nothing was sent.** Most likely the person did not write to your number in the last 24 hours. Meta takes a free text only in that time. After it, Meta takes only an approved template, and Statecraft does not send templates. With the test number, the receiver must also be entered under **To** on the API Setup page. Source: https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages
- **WhatsApp is not connected. Connect your WhatsApp Business number under Connected services.** Do part 5a.
- **Say the number with its country code.** Start with the country code, for example +1.

---

## Group B: Video (YouTube, Twitch, TikTok and other live places)

Section numbers in this group count inside this group.

Written and checked on 2026-12-23.

- The Statecraft names come from the code of this repository (Vue pages, English catalogue, connector files).
- The provider names come from the help pages of the provider. Each section gives the help page that was read.
- A name or a link that the help page did not show has the mark "(not confirmed)".
- No box was contacted. No account was opened. The pages of the provider that need a sign-in were not seen.

### Read this first: which one do I need?

| You want to | Use | Work at the provider |
|---|---|---|
| Send a live room to YouTube | **YouTube Live (stream key)**, section 1 | Copy 1 key. No app. |
| Send a live room to Twitch | **Twitch (stream key)**, section 3 | Copy 1 key. No app. |
| Send a live room to TikTok or another place | **Stream target (RTMP)**, section 5 | Copy 1 address and 1 key. No app. |
| Upload a video file to YouTube | **YouTube** (account), section 2 | Make a Google app. |
| Post in the chat of your Twitch channel | **Twitch** (account), section 4 | Make a Twitch app. |
| Upload a video file to TikTok | **TikTok** (account), section 6 | Make a TikTok app. |

For a first live broadcast, use a stream key.

**A Google Cloud API key is not a YouTube stream key.** An API key comes from the Google Cloud console. Statecraft has no box for it in these services. The stream key is in YouTube Studio (section 1, part 3).

**Secrets.** Paste each secret yourself. The assistant never reads it. Do not send a secret in chat.

The pages of Statecraft are described one time, in ["Where things are in Statecraft"](#where-things-are) near the top of this document.

---

<a id="svc-youtube_key"></a>

### 1. YouTube stream key

#### 1. What it gives you
A live room goes out to your YouTube channel. Work rows named in the broadcast code: W-0543, W-0545, W-0645.

#### 2. Before you start
YouTube states these conditions at https://support.google.com/youtube/answer/2474026?hl=en :
- You are 16 or older.
- The channel is verified.
- The channel had no live streaming restriction in the past 90 days.

YouTube also states: the first time, it can take up to 24 hours before live streaming is on. Do part 3 one day early.

#### 3. At YouTube
Use a computer.

1. Open https://www.youtube.com/verify . Enter your phone number. YouTube sends a code by text or voice call. Enter the code. Skip this step if the channel is verified.
2. Open https://studio.youtube.com/ . Sign in with the account of the channel.
3. At the top right, press **CREATE**, then **Go Live**. The Live Control Room opens.
4. Press the **Stream** tab.
5. If this is your first stream: edit the stream, then press **Create stream**.
6. Find the section **Stream key**. Copy the key. The copy button has the name **Copy** (not confirmed).
7. For a first test, make the stream private. Press **Edit** at the top right of the stream settings. Set the privacy to private. The default for an adult is public.

YouTube help that was read: https://support.google.com/youtube/answer/2907883?hl=en and https://support.google.com/youtube/answer/9854503?hl=en

#### 4. The value to carry

| Value | Secret? | Where it is |
|---|---|---|
| Stream key | **Yes.** Paste it yourself; the assistant never reads it. | YouTube Studio, **CREATE**, **Go Live**, **Stream** tab, section **Stream key** |

You do not need the stream URL. Statecraft has it already.

#### 5. In Statecraft

**(a) For yourself**

1. Open https://demo.worldofstatecraft.org/connections/services/youtube_key/setup . The title is **Set up YouTube Live (stream key)**.
2. Step **Who will own it**: press the card with your name. Under the name it says "Saved here as your own connection." Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Find your stream key**: the button **Open the YouTube Live (stream key) console** opens YouTube Studio in a new tab. Press **I did this, next**.
5. Step **Enter the values**: there is one box, **Stream key from YouTube Studio**. Paste the key. Press **Show** if you want to read it.
6. Press **Save**. The page goes to the next step by itself.
7. Step **Check the connection**: press **Check**. Read part 7 for the answer.
8. Press **I did this, next**. Step **What works now**: press **Done, back to Accounts and keys**.

**(b) For an organization**

1. Open **Accounts and payments** of the organization (see "Where things are in Statecraft", part 3).
2. In **Service**, choose **YouTube Live (stream key)**.
3. In **Name of the account**, write a name, for example `Main channel`.
4. In **Stream key from YouTube Studio**, paste the key.
5. Under **What the account may be used for**, **Stream live** has a tick. Keep it.
6. Press **Add the account**.
7. At the top of the card you read "The account is added. Its key is kept for the organization and is not shown again." The account is now in the list of the card, with the line "Uses a key. The key is kept for the organization and is not shown again."

The organization form gives no link to YouTube. Use part 3 of this section.

#### 6. Return address
None. A stream key has no sign-in.

#### 7. Check that it works
- **Yourself:** the button is **Check**, in the step **Check the connection**. The good answer is "The key is saved. A stream key has no test without a stream, so the box does not know yet whether it is right. Your first broadcast tests it: the room shows whether the service took the stream." This means only that the key is stored.
- After that check, the card **The connection** at the top of the page shows **Connected** and "Last check: It worked". This does not mean that YouTube accepted the key. It is a fault of the page (see the fault list).
- **Organization:** an account with a key has no test button.
- **The real test is a broadcast.** See section 7. The good line in the room is "(name of the place): the service takes the stream."

#### 8. Common errors

| Message | Fix |
|---|---|
| "The server address or the stream key is not written right. Copy both again from the service." | Copy the key again. Remove spaces. |
| "(name): the service did not take the stream." | In YouTube Studio, **Stream** tab, section **Stream key**, press **Reset** to get a new key. Save the new key in Statecraft. Start the broadcast again. |
| YouTube shows no **Stream** tab, or asks you to wait | Live streaming is not on yet. Verify the channel. Wait up to 24 hours. |

---

<a id="svc-youtube"></a>

### 2. YouTube account

#### 1. What it gives you
Statecraft reads your channel and your live broadcasts, uploads videos that you approve, and reads the stream key by itself when you go live. Work rows: W-0543, W-0643.

For live rooms only, use section 1. It is much shorter.

#### 2. Before you start
- A Google account with a YouTube channel.
- A Google Cloud project. You make it in part 3.
- For the live part: do steps 1 to 5 of section 1 first. YouTube must have one stream.

#### 3. At Google
Google shows the client secret in full one time only. Keep the Statecraft page open in a second tab.

**A. Make the project and turn on the YouTube service**

1. Open https://console.cloud.google.com/ . Sign in.
2. Use the project picker at the top to make a project, or choose one.
3. Open https://console.cloud.google.com/apis/library . Find **YouTube Data API v3** with the search box. Open it. Press **Enable** (not confirmed). Google's guide for this step: https://developers.google.com/youtube/v3/getting-started

**B. Set up the sign-in screen**

4. Open https://console.developers.google.com/auth/branding .
5. If you see "Google Auth platform not configured yet", press **Get Started**.
6. Under **App Information**: fill in **App name** (for example `Statecraft`) and choose a **User support email**. Press **Next**.
7. Under **Audience**: choose **External**. Press **Next**.
8. Under **Contact Information**: fill in **Email address**. Press **Next**.
9. Under **Finish**: read the policy. If you agree, tick **I agree to the Google API Services: User Data Policy**. Press **Continue**, then **Create**.
10. Open https://console.developers.google.com/auth/audience . Under **Test users**, press **Add users**. Enter the Google address of the channel. Press **Save**.
11. Open https://console.developers.google.com/auth/scopes . This is the page **Data Access**. Press **Add or Remove Scopes**. In the box **Manually add scopes**, enter the two lines below. Press **Update**, then **Save**.
    - `https://www.googleapis.com/auth/youtube.readonly`
    - `https://www.googleapis.com/auth/youtube.upload`

**C. Make the client**

12. Open https://console.developers.google.com/auth/clients . Press **CREATE CLIENT**.
13. Set the application type to **Web application**. Give it a name.
14. Under **Authorized redirect URIs**, add the return address from part 6.
15. Press **CREATE**.
16. Copy the **Client ID** and the **Client secret** now. After this window, Google shows only the last four characters of the secret.

Google help that was read: https://support.google.com/cloud/answer/15549257?hl=en (clients and secrets), https://developers.google.com/workspace/guides/configure-oauth-consent (steps 4 to 11), https://support.google.com/cloud/answer/15549945?hl=en (audience and test users).

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Client ID | No | The window after **CREATE**. Later: the page of the client at https://console.developers.google.com/auth/clients |
| Client secret | **Yes.** Paste it yourself; the assistant never reads it. | The window after **CREATE** only. If you lost it: open the client and press **Add Secret**. |

#### 5. In Statecraft

**(a) For yourself**

1. Open https://demo.worldofstatecraft.org/connections/services/youtube/setup . The title is **Set up YouTube**.
2. Step **Who will own it**: press the card with your name. Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Make an app at Google**: this step shows two values, each with a **Copy** button: **Return address (redirect address)** and **Permissions (scopes)**. They are the values for part 3, steps 14 and 11. Press **I did this, next**.
5. Step **Enter the values**: fill in the two boxes in this order.
   - **Client ID of your app**: the Client ID.
   - **Client secret of your Google OAuth client**: the Client secret.
6. Press **Save**. The page goes to the next step by itself.
7. Step **Sign in**: press **Sign in to YouTube**. Google opens in the same tab. Choose the account of the channel. Allow both permissions.
8. You come back to the same setup page. A line at the top says "The account is connected."
9. Step **Check the connection**: press **Check**.
10. Press **I did this, next**. Step **What works now**: press **Done, back to Accounts and keys**.

**(b) For an organization**

1. Open **Accounts and payments** of the organization.
2. In **Service**, choose **YouTube**. Do not choose the entry with "(stream key)".
3. Under the description, read the line "At the provider, register this return address:". The address after it is the one of part 6.
4. Fill in **Name of the account**, **Client ID of your app** and **Client secret of your Google OAuth client**, in this order.
5. Under **What the account may be used for**, look at the four ticks: **Read the account**, **Publish posts**, **Upload media**, **Stream live**. **Read the account** must have a tick, or the test is refused. If you chose a "(stream key)" service before in the same form, only **Stream live** has a tick. Tick the others yourself.
6. Press **Add and sign in**. Google opens. Sign in and allow access.
7. You come back to the first section (Overview) of the organization. A line at the top says "The account is connected for the organization." The account does not show there.
8. Press **Accounts and payments** again. The account is in the card **Outside accounts of the organization**, with "Signed in by (name) on (date)".

**See your channel, broadcasts and stream keys (your own account only)**

1. Open https://demo.worldofstatecraft.org/connections/services?open=youtube . The page is **Connected accounts**. The card **YouTube** is open at the top.
2. In that card, go down to the numbered step **Check that it works**. It is the last numbered step.
3. Press **Try it**. Three buttons show: **My channel**, **My live broadcasts**, **My stream keys**.
4. Press one. Under the buttons you read the name of the action and "The service did it" or "The service said no".
5. Press **Show what the service answered** to read the full answer. The answer of **My stream keys** contains your secret key. Do not show your screen.

You do not need to copy anything from there. Statecraft reads the key itself when you go live.

The organization page has no such buttons. See your channel at https://studio.youtube.com/ .

#### 6. Return address
`https://demo.worldofstatecraft.org/connections/services/youtube/oauth/callback`

It is the same for you and for an organization.

#### 7. Check that it works
- **Yourself:** the button **Check**, step **Check the connection** of the setup page. Success: "**It works.** It works. The service answered."
- **Organization:** the button **Test the account**, in the row of the account in the card **Outside accounts of the organization**. It shows after the sign-in. Success: "(name of the account) answered."

#### 8. Common errors

| Message | Fix |
|---|---|
| Google: `redirect_uri_mismatch` | The return address at Google is not exactly the one of part 6. Correct it in the client (part 3, step 14). |
| Google refuses the person who signs in | Add that Google address under **Test users** (part 3, step 10). |
| The sign-in stops after 7 days | The app is in **Testing**. Google ends the sign-in of a test user after seven days. At https://console.developers.google.com/auth/audience , press **Publish app**, then sign in again. Google can ask for a verification of the app. |
| "The service answered, but it refused the key or the password. Make a new key at the service, paste it again, and press Save." | These words also show for the answer 403. A cause can be that YouTube Data API v3 is off in the project (part 3, step 3). Turn it on, then press **Check again**. (This cause was not tested.) |
| "The organization has not allowed this account for "Read the account". An officer changes that on the organization page." | In the row of the account, tick **Read the account**. Press **Save the uses**. |
| "The service has no stream set up for this account." | Open the **Stream** tab in YouTube Studio one time (section 1, part 3), then try again. |
| "This Google account has no YouTube channel yet. Make one at YouTube first." | Make a channel with that account. |
| An uploaded video stays private | A note in the code of Statecraft says that Google keeps uploads of an unchecked app private. This was not confirmed at Google. |

---

<a id="svc-twitch_key"></a>

### 3. Twitch stream key

#### 1. What it gives you
A live room goes out to your Twitch channel. Work rows: W-0543, W-0545, W-0645.

#### 2. Before you start
A Twitch account. Use a computer browser.

#### 3. At Twitch
1. Open https://www.twitch.tv/ and sign in.
2. Press your profile at the top right. Press **Creator Dashboard**.
3. Open the menu on the left side. Press **Settings**, then **Stream**.
4. Copy the stream key. Statecraft calls it **Primary Stream key** (name not confirmed at Twitch).

A direct link is in the Statecraft setup: https://dashboard.twitch.tv/settings/stream (not confirmed at Twitch).

Twitch's developer page says only that the key is in the broadcaster dashboard: https://dev.twitch.tv/docs/video-broadcast/ . The menu path comes from a guide of another company: https://restream.io/learn/platforms/how-to-find-twitch-stream-key/

#### 4. The value to carry

| Value | Secret? | Where it is |
|---|---|---|
| Stream key | **Yes.** Paste it yourself; the assistant never reads it. | Creator Dashboard, **Settings**, **Stream** |

**A test that nobody sees.** Twitch's page names an addition for the end of the stream address: `?bandwidthtest=true`. Twitch says that it turns off live viewing of the stream. Statecraft puts the key at the end of the address. Thus you can add this text to the end of the key when you paste it. After the test, save the key again without that text. Source: https://dev.twitch.tv/docs/video-broadcast/ . This was not tested with Statecraft.

#### 5. In Statecraft

**(a) For yourself**

1. Open https://demo.worldofstatecraft.org/connections/services/twitch_key/setup . The title is **Set up Twitch (stream key)**.
2. Step **Who will own it**: press the card with your name. Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Find your stream key**: the button **Open the Twitch (stream key) console** opens the Twitch page in a new tab. Press **I did this, next**.
5. Step **Enter the values**: paste the key in the one box, **Primary Stream key from the Twitch dashboard**. Press **Save**.
6. Step **Check the connection**: press **Check**.
7. Press **I did this, next**, then **Done, back to Accounts and keys**.

**(b) For an organization**

1. Open **Accounts and payments** of the organization.
2. In **Service**, choose **Twitch (stream key)**.
3. Fill in **Name of the account**.
4. Paste the key in **Primary stream key from the Twitch dashboard**.
5. Keep the tick at **Stream live**. Press **Add the account**.

#### 6. Return address
None.

#### 7. Check that it works
The same as section 1, part 7. **Check** says only that the key is saved. The organization page has no test for a key. The first broadcast is the test. Success in the room: "(name of the place): the service takes the stream."

#### 8. Common errors

| Message | Fix |
|---|---|
| "The server address or the stream key is not written right. Copy both again from the service." | Copy the key again. Remove spaces. |
| "(name): the service did not take the stream." | Copy the key again, or reset it on the same Twitch page. Save it. Start again. A change of your Twitch password also makes a new key. |

---

<a id="svc-twitch"></a>

### 4. Twitch account

#### 1. What it gives you
Statecraft reads your Twitch account, reads the stream key by itself, posts approved messages in the chat of your channel, and changes the title of the channel. Work rows: W-0543, W-0643.

#### 2. Before you start
- A Twitch account with a verified email address.
- Two-factor sign-in is on. Twitch needs it before you can make an app.

#### 3. At Twitch
1. Open https://www.twitch.tv/settings/security . Turn on two-factor authentication.
2. Open https://dev.twitch.tv/console . Sign in. If you had the page open, load it again.
3. Press the tab **Applications**. Press **Register Your Application**.
4. **Name**: a name that no other Twitch app has, for example `Statecraft` with your channel name.
5. **OAuth Redirect URLs**: paste the return address from part 6. Press **Add**.
6. **Category**: choose the one that fits best. Statecraft does not use this value.
7. Tick **I'm not a robot**. Press **Create**.
8. In the tab **Applications**, under **Developer Applications**, press **Manage** beside your app.
9. Copy the **Client ID**.
10. Press **New Secret**. Copy the secret. A new secret stops the old one.

If the page asks for a client type, choose the type that has a client secret. Twitch's help page does not show this box (not confirmed).

Twitch help that was read: https://dev.twitch.tv/docs/authentication/register-app/

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Client ID | No | The page of your app (**Manage**) |
| Client secret | **Yes.** Paste it yourself; the assistant never reads it. | The same page, after you press **New Secret** |

You do not enter permissions at Twitch. The sign-in asks for them.

#### 5. In Statecraft

**(a) For yourself**

1. Open https://demo.worldofstatecraft.org/connections/services/twitch/setup . The title is **Set up Twitch**.
2. Step **Who will own it**: press the card with your name. Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Make an app at Twitch**: the value **Return address (redirect address)** is here with a **Copy** button. It is the value for part 3, step 5. Press **I did this, next**.
5. Step **Enter the values**: fill in **Client ID of your app**, then **Client secret of your Twitch app**. Press **Save**.
6. Step **Sign in**: press **Sign in to Twitch**. Allow access. You come back to this page with the line "The account is connected."
7. Step **Check the connection**: press **Check**.
8. Press **I did this, next**, then **Done, back to Accounts and keys**.

**(b) For an organization**

1. Open **Accounts and payments** of the organization.
2. In **Service**, choose **Twitch**. Do not choose the entry with "(stream key)".
3. Read the line "At the provider, register this return address:". It is the address of part 6.
4. Fill in **Name of the account**, **Client ID of your app** and **Client secret of your Twitch app**.
5. Under **What the account may be used for**: tick **Read the account** for the test and **Stream live** for broadcasts. Tick **Publish posts** for chat messages.
6. Press **Add and sign in**. Twitch opens. Allow access.
7. You come back to the first section (Overview). Press **Accounts and payments** to see the account.

**About "My stream key" and "Your user ID" (your own account only)**

You do not need this for a broadcast. Statecraft reads both values itself. To look at them:

1. Open https://demo.worldofstatecraft.org/connections/services?open=twitch . The card **Twitch** is open at the top of the page **Connected accounts**.
2. In the last numbered step, **Check that it works**, press **Try it**.
3. Press **My account**. Press **Show what the service answered**. The number after `"id"` is your user ID.
4. Type that number in the box **Your user ID**. It is above the button **My stream key**. Press **My stream key**. The answer is a secret.

The organization page has no such buttons. Read the key at Twitch (section 3, part 3).

#### 6. Return address
`https://demo.worldofstatecraft.org/connections/services/twitch/oauth/callback`

It is the same for you and for an organization.

#### 7. Check that it works
- **Yourself:** **Check**, step **Check the connection**. Success: "**It works.** It works. The service answered."
- **Organization:** **Test the account**, in the row of the account. Success: "(name of the account) answered."

#### 8. Common errors

| Message | Fix |
|---|---|
| Twitch refuses the return address | Compare it with part 6, letter by letter. Correct it on the page of your app. |
| "The provider refused the request." | The client secret can be wrong or old. Press **New Secret** at Twitch. Save it in Statecraft. Sign in again. |
| "The sign-in at the provider did not match this request. Start again." | More than 10 minutes went by, or a different sign-in was started in between. Press the sign-in button again. |
| "The client ID of the Twitch app is missing. Enter it on the connections page." | Fill in **Client ID of your app** and save. |
| A chat post is refused after an old sign-in | Sign in again, so Twitch asks for the chat permission. Statecraft says this in the step **What works now**. |

---

<a id="svc-rtmp"></a>

### 5. Another live place: Stream target (RTMP)

#### 1. What it gives you
A live room goes to any place that gives a server address and a stream key. TikTok LIVE is one example. Work rows: W-0543, W-0544, W-0645.

#### 2. Before you start
A place that shows you a server address and a stream key. The address starts with `rtmp://` or `rtmps://`.

#### 3. At the provider
The page is different for each place. Look for the live or streaming settings. The server address can have the name "Server URL", "Stream URL" or "ingest address".

**TikTok LIVE**

TikTok decides who gets a stream key. These conditions and steps come from a guide of another company (Restream), not from TikTok: 18 years or older; about 1,000 followers (this can vary by region); TikTok must approve the account for third-party tools; since 7 July 2025 at least 50% gaming content.

1. On a computer, sign in to TikTok. Press **Go LIVE** in the menu on the left. The page https://livecenter.tiktok.com/producer opens.
2. Go to the bottom of the page. Press the red button **Go LIVE**.
3. Choose a category and write a title. Press **Save & Go LIVE**. You are not live yet.
4. At the bottom, find **Server URL** and **Stream key**. Press **Copy** on the right.

If you do not see **Go LIVE**, your account has no access to this. Statecraft cannot change that.

Source: https://restream.io/learn/platforms/how-to-find-tiktok-stream-key/

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Server address | No | The streaming settings of the place. At TikTok: **Server URL** |
| Stream key | **Yes.** Paste it yourself; the assistant never reads it. | The same place |

If the server address ends in `/`, remove that last `/`. Statecraft puts one `/` between the address and the key.

#### 5. In Statecraft

**(a) For yourself**

1. Open https://demo.worldofstatecraft.org/connections/services/rtmp/setup . The title is **Set up Stream target (RTMP)**.
2. Step **Who will own it**: press the card with your name. Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Find the server address and the key**: press **I did this, next**. This step has no link to a provider.
5. Step **Enter the values**: fill in the two boxes in this order.
   - **Server address (for example rtmps://live.example.com/app)**: the server address only, without the key.
   - **Stream key**: the key.
6. Press **Save**.
7. Step **Check the connection**: press **Check**.
8. Press **I did this, next**, then **Done, back to Accounts and keys**.

To give it a name such as `TikTok`: open https://demo.worldofstatecraft.org/connections/services?open=rtmp . In the open card, the first box of the form is **Name of this account**. Fill it in and press **Save**. To add a second place: at the bottom of the same card, fill in **Add another account. Give it a name.** and press **Add account**.

**(b) For an organization**

1. Open **Accounts and payments** of the organization.
2. In **Service**, choose **Stream target (RTMP)**.
3. Fill in **Name of the account**, **Server address (for example rtmps://live.example.com/app)** and **Stream key**, in this order.
4. Keep the tick at **Stream live**. Press **Add the account**.

#### 6. Return address
None.

#### 7. Check that it works
**Check** looks only at the form of the address and the key. The answer is the same as in section 1, part 7. The first broadcast is the test.

#### 8. Common errors

| Message | Fix |
|---|---|
| "Server address (for example rtmps://live.example.com/app) must start with rtmp:// or rtmps://." (organization form) | You pasted a web address or the key. Paste the server address. |
| "The server address or the stream key is not written right. Copy both again from the service." | Look for spaces. Look for the key pasted in the address box. |
| "The stream address of this account is not usable." | The same fix. |
| "(name): the service did not take the stream." | Copy the key again. A place can give a new key for each stream. |

---

<a id="svc-tiktok"></a>

### 6. TikTok account

#### 1. What it gives you
Statecraft reads your TikTok profile and uploads a video that you approve. **It does not send a live room to TikTok.** For live, use section 5. Work row: W-0643.

#### 2. Before you start
- A TikTok account.
- A TikTok developer account: https://developers.tiktok.com/
- TikTok states: until the app passes TikTok's audit, every direct post is private.

#### 3. At TikTok
1. Open https://developers.tiktok.com/ . Sign in. Press the profile icon at the top. Press **Manage apps**. (The Statecraft setup links to https://developers.tiktok.com/apps/ ; that link was not confirmed at TikTok.)
2. Press **Connect an app**. At **Select the app owner**, choose the owner. Press **Confirm**.
3. For a test without a review: change the switch beside the app name to **Sandbox**. Press **Create Sandbox**. Give it a name. Press **Confirm**.
4. In **App details**, under **Basic information**: add the app icon, **App name**, **Category** and **Description**.
5. Under **Platforms**, choose **Web**. Enter `https://demo.worldofstatecraft.org`.
6. In **Products**, press **Add products**. Add **Login Kit**. In the settings of Login Kit, paste the return address from part 6 as **Redirect URI**.
7. Press **Add products** again. Add **Content Posting API**. In its settings, turn on **Direct Post**.
8. In **Scopes**, add these three: `user.info.basic`, `video.upload`, `video.publish`.
9. In a sandbox: press **Apply changes**.
10. In a sandbox: open **Sandbox settings**. Under **Target users**, press **Add account**. Sign in with the TikTok account that you will connect. TikTok says it can take up to one hour before the account shows.
11. In **Credentials** (under **App details**), copy the **Client key** and the **Client secret**. It is not confirmed if a sandbox has its own pair. Take them from the page that you see while the switch is at **Sandbox**.

TikTok states that a sandbox does not post public videos. For public posts, TikTok must review the app: put the switch at **Production**, verify your web address under **Verify URL ownership**, open **App review**, explain each product, add a demo video, press **Save**, then **Submit for review**.

TikTok help that was read: https://developers.tiktok.com/doc/getting-started-create-an-app/ , https://developers.tiktok.com/doc/add-a-sandbox/ , https://developers.tiktok.com/doc/content-posting-api-get-started/ , https://developers.tiktok.com/doc/login-kit-web/

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Client key | No | Page of the app, **App details**, **Credentials** |
| Client secret | **Yes.** Paste it yourself; the assistant never reads it. | The same place |

TikTok says **Client key**. One Statecraft step says "client ID". They are the same thing.

#### 5. In Statecraft

**(a) For yourself**

1. Open https://demo.worldofstatecraft.org/connections/services/tiktok/setup . The title is **Set up TikTok**.
2. Step **Who will own it**: press the card with your name. Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Make an app at TikTok**: the values **Return address (redirect address)** and **Permissions (scopes)** are here, each with a **Copy** button. Press **I did this, next**.
5. Step **Enter the values**: fill in **Client key of your app**, then **Client secret of your TikTok app**. Press **Save**.
6. Step **Sign in**: press **Sign in to TikTok**. Allow every permission. You come back with the line "The account is connected."
7. Step **Check the connection**: press **Check**.
8. Press **I did this, next**, then **Done, back to Accounts and keys**.

To see your profile: open https://demo.worldofstatecraft.org/connections/services?open=tiktok . In the open card **TikTok**, go to the last numbered step **Check that it works**. Press **Try it**, then **My profile**.

To upload a video, open https://demo.worldofstatecraft.org/workspace/posts . The page is **Outside posts**.

**(b) For an organization**

1. Open **Accounts and payments** of the organization.
2. In **Service**, choose **TikTok**.
3. Read the line "At the provider, register this return address:". It is the address of part 6.
4. Fill in **Name of the account**, **Client key of your app** and **Client secret of your TikTok app**.
5. Tick **Read the account**, **Publish posts** and **Upload media**. **Stream live** does nothing for TikTok.
6. Press **Add and sign in**. TikTok opens. Allow access.
7. You come back to the first section (Overview). Press **Accounts and payments** to see the account.

#### 6. Return address
`https://demo.worldofstatecraft.org/connections/services/tiktok/oauth/callback`

It is the same for you and for an organization. TikTok accepts only an `https` address with nothing after it (no `?` and no `#`).

#### 7. Check that it works
- **Yourself:** **Check**, step **Check the connection**. Success: "**It works.** It works. The service answered."
- **Organization:** **Test the account**, in the row of the account. Success: "(name of the account) answered."

#### 8. Common errors

| Message | Fix |
|---|---|
| TikTok refuses the return address | It must be in the settings of **Login Kit**, exactly as in part 6. |
| "TikTok has not reviewed the app yet, so it posts only to a private account. Set the account to private at TikTok, or ask TikTok to review the app." | Do one of the two. |
| "TikTok says the account did not allow posting videos. Sign in again and allow every permission the box asks for." | Sign in again and allow every permission. |
| "This box sends videos to TikTok. Photo posts need a web address that TikTok has checked, which is not built yet." | Use a video. |

---

<a id="svc-first-broadcast"></a>

### 7. Your first broadcast

#### Before you start
- One connected place from sections 1 to 5. You can also use only this box. Then you get a link and need no account.
- A computer with a current Chrome, Edge or Firefox.
- The stream server runs on the box. If it does not, the room says "Broadcasting is not set up on this box." The owner of the box opens https://demo.worldofstatecraft.org/connections/setup/stream_server (**Stream server for broadcasts**).

It is not known if the stream server of Demo runs now.

#### The guided way
1. Open https://demo.worldofstatecraft.org/flows/first-broadcast . The title is **Send your room to a live service**. The same guide starts with the button **Send a room to a live service** at the top of https://demo.worldofstatecraft.org/broadcasts/send .
2. Screen **Your room, live for others**: read it and go on.
3. Screen **Which service?**: choose **YouTube**, **Twitch**, **Facebook** or **Another service**. For TikTok LIVE, choose **Another service**.
4. Screen **Save the stream key**: press **Open the page**. The setup page of the stream key opens (sections 1, 3 or 5). Finish it. Then open the guide again with its link (step 1). The setup page has no button back to this guide.
5. Screen **Start the broadcast**: press **Open the page**. Your own room opens. Do the steps of "In the room" below. Then open the guide again.
6. Screen **Did the service take it?**: press **Look now**.
7. Success is the screen **Your room is live**. The other answer is **Not live yet**, with the reason on the screen before.

This guide knows only **your own stream key**. If you connected the YouTube or Twitch **account** (sections 2 and 4), or if the key belongs to an **organization**, the guide says that the service is not connected. In that case do not use the guide. Do the steps below.

#### In the room
1. Open https://demo.worldofstatecraft.org/civic/rooms/mine . Your own room opens.
2. Press **Join room**.
3. Press **Microphone off** and **Camera off** to turn them on. The buttons are in the row of the call controls.
4. Under the call controls, press **Broadcast this room**. This button shows only after you joined.
5. Under **Where does it go?**, tick the place, for example **YouTube Live (stream key)**. An account of an organization shows as "(name of the account) ((name of the organization))".
6. The first line of the list is **This box. You get a link that anyone can watch.** Remove its tick if you do not want a public link.
7. Under **Shape of the picture**, choose **Wide, for video sites and TV** or **Tall, for phones**.
8. Press **Go live**.
9. Look at the line of each place:
   - "(name): the box has not sent a picture yet." Wait a moment.
   - "(name): the service takes the stream." It works.
   - "(name): the service did not take the stream." Check the key, stop, and start again.
10. Look at the provider too: YouTube Studio (https://studio.youtube.com/ , **CREATE**, **Go Live**, **Stream**) or your Twitch channel.
11. Press **Stop broadcast** to end.

Everybody in the room sees "This room is being broadcast."

#### Plan a broadcast
1. Open the room and join the call (steps 1 and 2 above).
2. Below the broadcast part, press **Schedule a broadcast**.
3. Fill in **Title**, **Start time**, **End time**, **Who broadcasts** and **Where does it go?**.
4. Press **Save the schedule**. The answer is "The broadcast is scheduled."
5. Be in the call of the room in a browser at the start time. The page says: the broadcast starts by itself and stops at the end time.

#### Use OBS or another tool as the picture
1. Open https://demo.worldofstatecraft.org/broadcasts/send . The page is **Send a stream from another tool**.
2. In the card **Start a new stream**, fill in **Name of the stream** and tick the places under **Where does it go?**. Press **Start**.
3. The card **Paste these into your tool** shows a server address and a stream key. The key shows one time only.
4. In OBS: **Settings**, then **Stream**. Choose **Custom** as the service. Paste the address in the **Server** field and the key in the **Stream Key** field. Start the stream in OBS.

This key goes into OBS. It is not the key of YouTube or Twitch.

#### Common errors

| Message | Fix |
|---|---|
| "No streaming account is connected yet." | Press the link **Connect a streaming account** beside it. For an account of an organization: **Stream live** must have a tick, and you must be the agent or hold a staff task. |
| "Broadcasting is not set up on this box." | The owner of the box starts the stream server. |
| "This browser cannot record a broadcast. Use a current Chrome, Edge or Firefox." | Change the browser. |
| "Choose at least one place to broadcast to." | Tick one place. |
| "The host of this room ended your broadcast. You can broadcast this room again when the host allows it." | The host of the room presses **Allow again** beside your name. |
| "This box has no public stream address yet. The person who runs the box sets it. …" (OBS page) | The owner of the box sets the public stream address. |

---

## Group C: Social (X, LinkedIn, Reddit, Mastodon, Bluesky, Pinterest, Telegram, Discord)

Section numbers in this group count inside this group.

For Demo, https://demo.worldofstatecraft.org . Checked against the code and the provider pages on 2026-12-23.

**Read this first**

- Statecraft has two places for an account. **Your own** account: the setup page of the service. The account of an **organization**: the page of that organization, "Accounts and payments". The two do not share anything. An account you save for yourself does not show for the organization.
- "(name not confirmed)" means that the desk could not read the word on a page of the provider. The page needs a sign-in, or it did not open. Look for the closest word.
- "(name from another guide)" means that a guide of another company gives the word. The provider can change it.
- No sender has posted to a real service yet (work row W-0643). Your first post is the first real test.
- A return address is the web address the provider sends you back to. It must be exactly the same at the provider.
- Sign in at Statecraft in the same browser before you start.

The pages of Statecraft are described one time, in ["Where things are in Statecraft"](#where-things-are) near the top of this document.

**What each service can do now**

| Service | Publishes posts | For an organization | Easy start |
|---|---|---|---|
| Discord webhook | Yes | Yes | 1, the fastest |
| Telegram bot | Yes | Yes | 2 |
| Mastodon | Yes | Yes, with the access token | 3 |
| Discord bot | Yes | Yes, also roles | 4 |
| LinkedIn | Yes, on a personal profile or on a Page | Yes, on a Page or on the profile of the officer. LinkedIn must approve the app for a Page | 5 |
| X | Yes, X charges money | Yes | 6 |
| Reddit | Yes, Reddit must approve first | Yes | 7 |
| Pinterest | No, reads only | Yes, reads only | Not needed now |
| Bluesky | No, reads only | No | Not needed now |
| Discord account | No, reads only | Yes, no use | Not needed now |

<a id="svc-x"></a>

### X (x)

#### 1. What it gives you

The box reads your X account and publishes posts with pictures and videos. Work rows: W-0643 (posting), W-0641 (organization accounts).

#### 2. What you need before you start

- An X account. For an organization: the X account of the organization.
- Money on the X developer account. X charges for each call and lists no free plan on its price page: https://docs.x.com/x-api/getting-started/pricing . It lists 0.015 US dollars for a post and 0.200 for a post with a link (read on 2026-12-23).

#### 3. At the provider

1. Open https://console.x.com and sign in with the X account. X calls this page the "Developer Console". (The button "Open the X console" on the setup page opens an older address, https://developer.x.com/en/portal/dashboard . The desk could not open that address. Use console.x.com.)
2. Buy credits in this console. The price page of X says "Purchase credits upfront in the Developer Console" (menu name not confirmed). Without credits the calls can be refused.
3. Press "Create App" (the menu it is in is not confirmed; look for "Apps"). Enter a name, a description and the use.
4. Open the app. Open its settings ("App settings") and find the authentication settings: "User authentication settings", button "Set up" (name from another guide).
5. In "App permissions", choose "Read and write" (X names this choice for older apps; not confirmed for new apps).
6. As the type of app, choose "Web App, Automated App or Bot" (name from another guide; X help lists "Web App" and "Automated App / Bot"). These two types get a Client Secret.
7. In "Callback URI / Redirect URL" (name from another guide; X help says "Callback URLs"), paste the return address from part 6.
8. In "Website URL" (name not confirmed), type `https://demo.worldofstatecraft.org`.
9. Save. X shows the "Client ID" and the "Client Secret". Copy both now. X help says that credentials are shown only once.
10. Later you find the Client ID, and the Client Secret, in the section "Keys and Tokens" of the app.

Help of X: https://docs.x.com/fundamentals/developer-apps and https://docs.x.com/resources/fundamentals/authentication/oauth-2-0/authorization-code (the second link is the button "Open the guide of the provider" on the setup page).

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Client ID | No | Shown after you save "User authentication settings"; later in "Keys and Tokens" |
| Client Secret | Secret. Paste it yourself; the assistant never reads it. | The same place, under the Client ID |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/x/setup . The page title is "Set up X".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make an app at X": copy the box "Return address (redirect address)" with its Copy button. Do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Client ID of your app"; "Client secret of your X app (leave empty for a public client)": paste the Client Secret. Do not leave it empty for the app type of part 3. Press "Save". The page goes to the next step.
6. Step "Sign in": press "Sign in to X". Allow the access at X. You come back to this page and read "The account is connected."
7. Step "Check the connection": press "Check". See part 7.
8. Step "What works now": press "Done, back to Accounts and keys".

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=x . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "My account". The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "X".
5. Under it you read "At the provider, register this return address:" and the address. It must be the address in part 6.
6. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Client ID of your app"; "Client secret of your X app (leave empty for a public client)".
7. Under "What the account may be used for", leave "Read the account", "Publish posts" and "Upload media" ticked. "Stream live" has no effect here; you can clear it.
8. Press "Add and sign in". X opens. Sign in with the account of the organization and allow the access.
9. You come back to the Overview of the organization and read "The account is connected for the organization." Press "Accounts and payments" again to see the account. If the sign-in did not finish, the account shows "Not signed in yet": press "Sign in to the account" under it.

#### 6. The return address

Paste this at the provider, with no space and no slash at its end. It is the same for a person and for an organization:

```
https://demo.worldofstatecraft.org/connections/services/x/oauth/callback
```

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered." (the page writes "It works." two times). The card "The connection" at the top of the page then shows "Connected".
- Organization: open "Accounts and payments". On the card "Outside accounts of the organization", find the account in the list. Press "Test the account" under its name. Success is a line near the top of the card: "(name of the account) answered." The button shows only when the account is signed in.
- Real test of posting: open https://demo.worldofstatecraft.org/workspace/posts . In "Posts of", choose "You" or the organization. Press "New post". In "Account to post to", choose the account. Write the "Text". Set the "Publish time". Press "Check" (success: "The check found no problems."), then "Save the draft". Under "The queue by day", find the post and press "Approve". (A person who is not an officer of the organization sees "Ask for approval". An officer then approves.) When it is out, the post shows "Sent" and the link "See the post on the platform".

#### 8. Common errors

- X says that something went wrong at the sign-in: the return address at X is not exactly the one in part 6. X asks for an exact match.
- "The X app of this account has no access to posting. Check the access level of the app at X.": set the permissions to read and write, then sign in again.
- "X refuses a post that repeats an earlier post of this account.": change the text.
- Do not copy the "API Key" or the "Bearer Token". Statecraft needs the OAuth 2.0 Client ID.
- "The provider refused the request.": the client ID, the secret or the return address is wrong. Copy all three again and sign in again.
- "The sign-in at the provider did not match this request. Start again.": more than 10 minutes passed, or another tab was used. Press the sign-in button again.

<a id="svc-linkedin"></a>

### LinkedIn (linkedin)

#### 1. What it gives you

The box publishes posts on your personal profile, or on a LinkedIn Page you manage. Work rows: W-0643, W-0641. The guide asks first: "Where do your posts go on LinkedIn?" The two answers need two different apps at LinkedIn.

**For a Page** (read at Microsoft Learn on 2026-12-24):

- The app needs the product "Community Management API". It gives `w_organization_social` and `rw_organization_admin`. List: https://learn.microsoft.com/en-us/linkedin/marketing/increasing-access
- Request it only with a new app that has no other product. LinkedIn checks the request. What it checks: https://learn.microsoft.com/en-us/linkedin/marketing/community-management-app-review
- A super admin of the Page verifies the app: tab "Settings", "Verify", "Generate URL", "Copy URL". Help: https://www.linkedin.com/help/linkedin/answer/a1665329
- The first tier (Development) gives 500 calls a day for an app and 100 for a person, for 12 months. Then ask for the Standard tier.
- Until LinkedIn approves the request, the sign-in for a Page does not work. Connect one more account for your profile to post now.
- Not confirmed: the words on the button beside the product, and the time LinkedIn takes.

Parts 2 to 5 below are for a personal profile.

#### 2. What you need before you start

- A LinkedIn account.
- A LinkedIn Page (company page). LinkedIn ties each app to a page. You can make a page in the form.
- A square logo picture, and a web address with a privacy policy.

#### 3. At the provider

1. Open https://www.linkedin.com/developers/apps/new and sign in.
2. Fill in "App name", "LinkedIn Page" and "Privacy policy URL". Press "Upload a logo". Tick "I have read and agree to these terms". Press "Create app". Help: https://www.linkedin.com/help/learning/answer/a1667239
3. Open the app at https://www.linkedin.com/developers/apps and press the tab "Products".
4. Add the product "Share on LinkedIn" (button "Request access"; button name not confirmed). This gives the permission `w_member_social`. Help: https://learn.microsoft.com/en-us/linkedin/consumer/integrations/self-serve/share-on-linkedin
5. Add the product "Sign In with LinkedIn using OpenID Connect" in the same way. The sign-in of Statecraft asks for `openid`, `profile` and `w_member_social`. LinkedIn answers "Invalid scope" when the app does not have all three.
6. Press the tab "Auth". Copy the "Client ID" and the "Client Secret". (The setup page of Statecraft says "Primary Client Secret"; name not confirmed.)
7. On the same tab "Auth", find the redirect URLs (LinkedIn help says "Redirect URLs"; the full name of the box is not confirmed). Add the return address from part 6. Save. The tab "Auth" also lists the permissions (scopes) the app has now.

Help: https://learn.microsoft.com/en-us/linkedin/shared/authentication/authorization-code-flow

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Client ID | No | Tab "Auth" of the app |
| Client Secret | Secret. Paste it yourself; the assistant never reads it. | Tab "Auth" of the app, under the Client ID |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/linkedin/setup . The page title is "Set up LinkedIn".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make an app at LinkedIn": copy the box "Return address (redirect address)" with its Copy button. Do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Client ID of your app"; "Client secret of your LinkedIn app". Press "Save". The page goes to the next step.
6. Step "Sign in": press "Sign in to LinkedIn". Allow the access at LinkedIn. You come back to this page and read "The account is connected."
7. Step "Check the connection": press "Check". See part 7.
8. Step "What works now": press "Done, back to Accounts and keys".

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=linkedin . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "My profile". The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "LinkedIn".
5. Under it you read "At the provider, register this return address:" and the address. It must be the address in part 6.
6. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Client ID of your app"; "Client secret of your LinkedIn app".
7. Under "What the account may be used for", leave "Read the account", "Publish posts" and "Upload media" ticked. "Stream live" has no effect here; you can clear it.
8. Press "Add and sign in". LinkedIn opens. Sign in with the account of the organization and allow the access.
9. You come back to the Overview of the organization and read "The account is connected for the organization." Press "Accounts and payments" again to see the account. If the sign-in did not finish, the account shows "Not signed in yet": press "Sign in to the account" under it.

**Attention.** With the answer "My own profile", posts go out on the personal profile of the officer who signs in. With "A LinkedIn Page", they go out on the Page. The page "Outside posts" says which one, beside the button "Approve".

#### 6. The return address

Paste this at the provider, with no space and no slash at its end. It is the same for a person and for an organization:

```
https://demo.worldofstatecraft.org/connections/services/linkedin/oauth/callback
```

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered." (the page writes "It works." two times). The card "The connection" at the top of the page then shows "Connected".
- Organization: open "Accounts and payments". On the card "Outside accounts of the organization", find the account in the list. Press "Test the account" under its name. Success is a line near the top of the card: "(name of the account) answered." The button shows only when the account is signed in.
- Real test of posting: open https://demo.worldofstatecraft.org/workspace/posts . In "Posts of", choose "You" or the organization. Press "New post". In "Account to post to", choose the account. Write the "Text". Set the "Publish time". Press "Check" (success: "The check found no problems."), then "Save the draft". Under "The queue by day", find the post and press "Approve". (A person who is not an officer of the organization sees "Ask for approval". An officer then approves.) When it is out, the post shows "Sent" and the link "See the post on the platform".

#### 8. Common errors

- LinkedIn: "Redirect_uri doesn't match": add the exact address of part 6 on the tab "Auth".
- LinkedIn: "Invalid scope": one of the two products of steps 4 and 5 is missing. Add it and sign in again.
- After about 60 days the access ends: "No account is signed in, or the provider ended the sign-in." LinkedIn gives a renewal only to selected partners. Press "Sign in again". Do this every 60 days.
- "LinkedIn refuses a post that repeats an earlier post of this account.": change the text.
- "The provider refused the request.": the client ID, the secret or the return address is wrong. Copy all three again and sign in again.
- "The sign-in at the provider did not match this request. Start again.": more than 10 minutes passed, or another tab was used. Press the sign-in button again.

<a id="svc-reddit"></a>

### Reddit (reddit)

#### 1. What it gives you

The box reads your Reddit account and submits a text post, or a post with one picture, to a community. Work rows: W-0643, W-0641.

#### 2. What you need before you start

- A Reddit account.
- **Approval by Reddit. Read this first.** Reddit stopped free self-service access in November 2025. You must ask and wait for approval (source: the n8n guide below). News reports found by search also say that Reddit took no new requests after 31 October 2026 and ends its public access in March 2027 (not confirmed: the desk did not open a page of Reddit that says this).
- If you have no approved app now, do Reddit last, or leave it out and post by hand.

#### 3. At the provider

1. Read the "Responsible Builder Policy" of Reddit: https://support.reddithelp.com/hc/en-us/articles/42728983564564-Responsible-Builder-Policy (link read in the n8n guide of step 2; the page answered the desk with code 403).
2. Send the request for access through the "Developer Support form" of Reddit: https://support.reddithelp.com/hc/en-us/requests/new?ticket_form_id=14868593862164 (link read in the same guide; code 403 for the desk). Wait for the approval. Source for steps 1 and 2: https://docs.n8n.io/integrations/builtin/credentials/reddit
3. After the approval, open https://www.reddit.com/prefs/apps and sign in. The path by menu is: your profile, "Settings", "Privacy", "Third-party app authorizations", "are you a developer? create an app". (The page answered the desk with code 403, so the names in steps 4 to 8 are not confirmed.)
4. Go to the end of the page. Press "create an app" (it can read "create another app").
5. In "name", type a name for this box.
6. As the app type, choose "web app" (name not confirmed). Do not choose "script" or "installed app".
7. In "redirect uri", paste the return address from part 6.
8. Press "create app" (name not confirmed).
9. The client ID is the short text under the name of the app. The secret is beside the word "secret".

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Client ID | No | https://www.reddit.com/prefs/apps , under the name of the app |
| Secret | Secret. Paste it yourself; the assistant never reads it. | The same box, beside "secret" |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/reddit/setup . The page title is "Set up Reddit".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make an app at Reddit": copy the box "Return address (redirect address)" with its Copy button. Do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Client ID of your app"; "Secret of your Reddit app". Press "Save". The page goes to the next step.
6. Step "Sign in": press "Sign in to Reddit". Allow the access at Reddit. You come back to this page and read "The account is connected."
7. Step "Check the connection": press "Check". See part 7.
8. Step "What works now": press "Done, back to Accounts and keys".

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=reddit . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "My account". The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "Reddit".
5. Under it you read "At the provider, register this return address:" and the address. It must be the address in part 6.
6. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Client ID of your app"; "Secret of your Reddit app".
7. Under "What the account may be used for", leave "Read the account", "Publish posts" and "Upload media" ticked. "Stream live" has no effect here; you can clear it.
8. Press "Add and sign in". Reddit opens. Sign in with the account of the organization and allow the access.
9. You come back to the Overview of the organization and read "The account is connected for the organization." Press "Accounts and payments" again to see the account. If the sign-in did not finish, the account shows "Not signed in yet": press "Sign in to the account" under it.

#### 6. The return address

Paste this at the provider, with no space and no slash at its end. It is the same for a person and for an organization:

```
https://demo.worldofstatecraft.org/connections/services/reddit/oauth/callback
```

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered." (the page writes "It works." two times). The card "The connection" at the top of the page then shows "Connected".
- Organization: open "Accounts and payments". On the card "Outside accounts of the organization", find the account in the list. Press "Test the account" under its name. Success is a line near the top of the card: "(name of the account) answered." The button shows only when the account is signed in.
- Real test of posting: open https://demo.worldofstatecraft.org/workspace/posts . In "Posts of", choose "You" or the organization. Press "New post". In "Account to post to", choose the account. Fill in "Community (subreddit)" (for example the name after r/) and "Title". Write the "Text". Set the "Publish time". Press "Check" (success: "The check found no problems."), then "Save the draft". Under "The queue by day", find the post and press "Approve". (A person who is not an officer of the organization sees "Ask for approval". An officer then approves.) When it is out, the post shows "Sent" and the link "See the post on the platform".

#### 8. Common errors

- "This account may not post in this community.", "This community does not take text posts.": the community has its own rules. Choose another one.
- "This community asks for a flair on each post, which the box does not set yet.": post there by hand.
- "Reddit asks this account to wait before it posts again. The box tries again later.": do nothing.
- "The provider refused the request.": the client ID, the secret or the return address is wrong. Copy all three again and sign in again.
- "The sign-in at the provider did not match this request. Start again.": more than 10 minutes passed, or another tab was used. Press the sign-in button again.

<a id="svc-mastodon"></a>

### Mastodon (mastodon, and the access token form of an organization)

#### 1. What it gives you

The box reads your account on a Mastodon server and publishes posts. Work rows: W-0643, W-0641.

**Which way to use.** For an organization, use "Mastodon (access token)". It needs no sign-in and it does not run out. The sign-in way has a fault in the app now: the box treats the sign-in as ended after about one hour (see part 8).

#### 2. What you need before you start

- An account on any Mastodon server. It is free.
- The address of that server.

#### 3. At the provider

1. Sign in at your own Mastodon server, for example https://mastodon.social .
2. Open "Preferences", then "Development". On a phone, "Preferences" is in the menu of the web page of your server, not in each phone app. The direct address is `https://(your server)/settings/applications` , for example https://mastodon.social/settings/applications (the address needs a sign-in; not opened by the desk).
3. Press "New application" (name not confirmed).
4. In "Application name" (name not confirmed), type a name for this box.
5. In "Redirect URI" (name not confirmed), delete the text that is there. Paste the return address from part 6. (For the access token way, leave the text as it is.)
6. In the list of scopes, tick `read:accounts`, `write:statuses` and `write:media`. Clear the others.
7. Press "Submit". The list of your applications shows the app. Press its name.
8. The page shows the "Client key", the "Client secret" and "Your access token" (the last name is not confirmed).

Help: https://www.home-assistant.io/integrations/mastodon (a guide of another company; it names "Preferences", "Development", "Submit", "Client key" and "Client secret"). The page of Mastodon itself, https://docs.joinmastodon.org/client/token/ , shows the same values for programmers only.

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Address of your server | No | The web address you sign in at, for example `https://mastodon.social` |
| Client key (sign-in way) | No | Page of the application |
| Client secret (sign-in way) | Secret. Paste it yourself; the assistant never reads it. | Page of the application |
| Your access token (access token way) | Secret. Paste it yourself; the assistant never reads it. | Page of the application |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/mastodon/setup . The page title is "Set up Mastodon".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make an application on your server": copy the box "Return address (redirect address)" with its Copy button. Do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Address of your server (for example https://mastodon.social)"; "Client key of the application"; "Client secret of the application you made on your server". Press "Save". The page goes to the next step.
6. Step "Sign in": press "Sign in to Mastodon". Allow the access at Mastodon. You come back to this page and read "The account is connected."
7. Step "Check the connection": press "Check". See part 7.
8. Step "What works now": press "Done, back to Accounts and keys".

A person has no field for the access token.

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=mastodon . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "My account", and "Publish a post" with the box "Text of the post". "Publish a post" posts at once. The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "Mastodon (access token)".
5. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Address of your server (for example https://mastodon.social)", with https://; "Access token of the application on your server": paste "Your access token".
6. Under "What the account may be used for", "Publish posts" and "Upload media" are ticked. Leave them.
7. Press "Add the account". You read "The account is added. Its key is kept for the organization and is not shown again."

The same list also has "Mastodon". That is the sign-in way: it asks for the server address, the client key and the client secret, shows the return address, and its button is "Add and sign in".

#### 6. The return address

Paste this at the provider, with no space and no slash at its end. It is the same for a person and for an organization:

```
https://demo.worldofstatecraft.org/connections/services/mastodon/oauth/callback
```

The access token way of an organization needs no return address.

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check" directly after the sign-in. Success is a green line under the button: "It works. It works. The service answered."
- Organization, access token way: there is no test button. The first real post is the test.
- Organization, sign-in way: on the card "Outside accounts of the organization", press "Test the account" under the name of the account. Success is "(name of the account) answered."
- Real test of posting: open https://demo.worldofstatecraft.org/workspace/posts . In "Posts of", choose "You" or the organization. Press "New post". In "Account to post to", choose the account. Write the "Text". Set the "Publish time". Press "Check" (success: "The check found no problems."), then "Save the draft". Under "The queue by day", find the post and press "Approve". (A person who is not an officer of the organization sees "Ask for approval". An officer then approves.) When it is out, the post shows "Sent" and the link "See the post on the platform".

#### 8. Common errors

- "No account is signed in, or the provider ended the sign-in." about one hour after a good sign-in: this is a fault in the app, not your mistake. Press "Sign in again" to work for one more hour. For lasting use, take the access token way of an organization.
- Mastodon: "The redirect uri included is not valid.": the "Redirect URI" of the application is not the address in part 6.
- Mastodon: "The requested scope is invalid, unknown, or malformed.": tick the three scopes of step 6.
- "Address of your server ... must be a web address that starts with https://.": type the address with https:// in front.
- "The Mastodon server says the text is too long for it.": make the text shorter.

<a id="svc-bluesky"></a>

### Bluesky (bluesky)

#### 1. What it gives you

The box can sign in to your Bluesky account and read who you are. **It cannot publish a post.** There is no sender for Bluesky in the code, and the account does not show on the page "Outside posts". The work row of a Bluesky connection (W-0753) is closed as not needed. You can leave this service out.

#### 2. What you need before you start

- A Bluesky account.
- No plan and no developer app.

#### 3. At the provider

1. Open https://bsky.app/settings/app-passwords and sign in (the address needs a sign-in; not opened by the desk).
2. Or go by menu: "Settings", "Privacy and security", "App passwords" (names from other guides; one guide says it can be under "Advanced").
3. Press "Add App Password" (name from another guide).
4. Give it a name, for example statecraft. You do not need the access to direct messages.
5. Copy the password at once. It looks like `xxxx-xxxx-xxxx-xxxx`. Do not use your main password.

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Handle | No | Your profile, for example `name.bsky.social`. Type it without @ |
| App password | Secret. Paste it yourself; the assistant never reads it. | Shown once, when you make it |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/bluesky/setup . The page title is "Set up Bluesky". Use this link: the first-start page "Connect" has no card for Bluesky.
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make an app password": do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Your handle (for example name.bsky.social)"; "Server, when it is not bsky.social": leave it empty; "App password (make one in Bluesky settings)". Press "Save". The page goes to the next step.
6. Step "Check the connection": press "Check". See part 7.
7. Step "What works now": press "Done, back to Accounts and keys".

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=bluesky . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "My session". The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization**

Not offered. "Bluesky" is not in the list "Service" of an organization. Post by hand at https://bsky.app .

#### 6. The return address

None. This service has no sign-in and asks for no return address.

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered."

#### 8. Common errors

- "The address is not allowed or is not written right.": for Bluesky this also means that the handle or the app password was refused. Check the handle, make a new app password, and leave the server box empty.

<a id="svc-pinterest"></a>

### Pinterest (pinterest)

#### 1. What it gives you

The box reads your Pinterest account and your boards. **It cannot publish a pin.** There is no sender for Pinterest in the code, and the account does not show on the page "Outside posts".

#### 2. What you need before you start

- A Pinterest **business** account with a confirmed email address.
- Trial access, which Pinterest must approve. You get an email.

#### 3. At the provider

1. Open https://developers.pinterest.com/apps/ (the page "My apps"). Sign in with the business account and accept the "Developer Terms of Service".
2. Press "Connect app". Fill in the form. The app name must not contain the word Pinterest. Send it.
3. Wait for the email of Pinterest that approves the trial access.
4. Open "My apps" again. Your app shows its app ID and its app secret.
5. Press "Manage" at the app. Open the tab "Configure".
6. Scroll to "Redirect URIs". Paste the return address from part 6. Press "Add".

Help: https://developers.pinterest.com/docs/getting-started/connect-app/

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| App ID | No | "My apps" |
| App secret | Secret. Paste it yourself; the assistant never reads it. | "My apps" |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/pinterest/setup . The page title is "Set up Pinterest".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make an app at Pinterest": copy the box "Return address (redirect address)" with its Copy button. Do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "App ID"; "App secret of your Pinterest app". Press "Save". The page goes to the next step.
6. Step "Sign in": press "Sign in to Pinterest". Allow the access at Pinterest. You come back to this page and read "The account is connected."
7. Step "Check the connection": press "Check". See part 7.
8. Step "What works now": press "Done, back to Accounts and keys".

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=pinterest . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "My boards". The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "Pinterest".
5. Under it you read "At the provider, register this return address:" and the address. It must be the address in part 6.
6. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "App ID"; "App secret of your Pinterest app".
7. Under "What the account may be used for", only "Read the account" has a use now. You can clear the others.
8. Press "Add and sign in". Pinterest opens. Sign in with the account of the organization and allow the access.
9. You come back to the Overview of the organization and read "The account is connected for the organization." Press "Accounts and payments" again to see the account. If the sign-in did not finish, the account shows "Not signed in yet": press "Sign in to the account" under it.

#### 6. The return address

Paste this at the provider, with no space and no slash at its end. It is the same for a person and for an organization:

```
https://demo.worldofstatecraft.org/connections/services/pinterest/oauth/callback
```

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered." (the page writes "It works." two times). The card "The connection" at the top of the page then shows "Connected".
- Organization: open "Accounts and payments". On the card "Outside accounts of the organization", find the account in the list. Press "Test the account" under its name. Success is a line near the top of the card: "(name of the account) answered." The button shows only when the account is signed in.

#### 8. Common errors

- The sign-in page of Pinterest shows an error about the redirect: the address must match part 6 exactly.
- You see no app ID: the trial access is not approved yet. Wait for the email.
- Pins made with trial access are seen only by you. This is a rule of Pinterest: https://developers.pinterest.com/docs/key-concepts/access-tiers/
- "The provider refused the request.": the client ID, the secret or the return address is wrong. Copy all three again and sign in again.
- "The sign-in at the provider did not match this request. Start again.": more than 10 minutes passed, or another tab was used. Press the sign-in button again.

<a id="svc-telegram"></a>

### Telegram bot (telegram)

#### 1. What it gives you

A bot of yours sends messages and files to a Telegram channel or chat. Work rows: W-0643, W-0641.

#### 2. What you need before you start

- A Telegram account on your phone.
- For a channel: the right to add an admin to it.

#### 3. At the provider

1. Open https://t.me/botfather and press Start. Look for the mark of a verified account.
2. Send `/newbot`.
3. Send a name for the bot, for example Coalition News.
4. Send a user name for the bot. It must end in "bot", for example coalition_news_bot.
5. BotFather answers with the token. It looks like `110201543:AAHdqTcvCH1...`. Copy all of it.
6. Open your channel in Telegram. Press the name of the channel at the top, then the edit control, then "Administrators", then "Add Admin" (names not confirmed). Search the user name of the bot, add it and let it post messages.
7. Note the public name of the channel, for example @yourchannel.

Help: https://core.telegram.org/bots/features

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Bot token | Secret. Paste it yourself; the assistant never reads it. | The message of BotFather. Send `/token` to BotFather to get a new one |
| Name of the channel | No | The info page of the channel, for example `@yourchannel`. You type it in each post; it is not saved with the account |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/telegram/setup . The page title is "Set up Telegram bot".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make a bot with BotFather": do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Bot token from BotFather". Press "Save". The page goes to the next step.
6. Step "Check the connection": press "Check". See part 7.
7. Step "What works now": press "Done, back to Accounts and keys".

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=telegram . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "About the bot", and "Send a message" with the boxes "Chat ID" and "Message". In "Chat ID", type @yourchannel. "Send a message" sends at once. The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "Telegram bot".
5. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Bot token from BotFather".
6. Under "What the account may be used for", "Publish posts" and "Upload media" are ticked. Leave them.
7. Press "Add the account". You read "The account is added. Its key is kept for the organization and is not shown again."

#### 6. The return address

None. This service has no sign-in and asks for no return address.

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered." (the page writes "It works." two times). The card "The connection" at the top of the page then shows "Connected".
- Organization: there is no test button for this account. The page only says "Uses a key." The first real post is the test (see below).
- Real test of posting: open https://demo.worldofstatecraft.org/workspace/posts . In "Posts of", choose "You" or the organization. Press "New post". In "Account to post to", choose the account. In "Channel or chat (for example @yourchannel)", type the name of the channel with @. Write the "Text". Set the "Publish time". Press "Check" (success: "The check found no problems."), then "Save the draft". Under "The queue by day", find the post and press "Approve". (A person who is not an officer of the organization sees "Ask for approval". An officer then approves.) When it is out, the post shows "Sent" and the link "See the post on the platform".

#### 8. Common errors

- "Telegram refused the bot token. Paste a new token from BotFather on the connections page.": send `/token` to BotFather. Person: paste the new token in the step "Enter the values". Organization: press "Remove" and add the account again.
- "Telegram did not find this channel or chat. Check its name, and add the bot to it.": do step 6 of part 3.
- "The bot may not post in this channel. Make the bot an admin of the channel.": do step 6 of part 3.
- A private chat has no @name. It has a number, and no page of the box shows that number. Use a public channel. That is the simple way.

<a id="svc-discord_hook"></a>

### Discord webhook (discord_hook)

#### 1. What it gives you

Posts and files go to one Discord channel. This is the shortest way to post to Discord: no app and no bot. Work rows: W-0643, W-0641.

#### 2. What you need before you start

- A Discord server where you have the right "Manage Webhooks". The owner of the server has it.

#### 3. At the provider

The help page of Discord answered the desk with code 403. The names in steps 2 to 6 are not confirmed.

1. Open https://discord.com/app and open your server. A computer is easier than a phone.
2. Press the name of the server at the top left, then "Server Settings".
3. Press "Integrations".
4. Press "Create Webhook". (When there are webhooks already, press "Webhooks", then "New Webhook".)
5. Give it a name and choose the channel.
6. Press "Copy Webhook URL". Save the changes.

The setup page of Statecraft gives a second way: the settings of the channel (the wheel beside the channel name), then "Integrations", then "Webhooks".

Help: https://support.discord.com/hc/en-us/articles/228383668-Intro-to-Webhooks (this is the link of the button "Open the guide of the provider"; not opened by the desk).

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Webhook address (Webhook URL) | Secret. It is like a password: anyone who has it can post. Paste it yourself; the assistant never reads it. | The button "Copy Webhook URL". It starts with `https://discord.com/api/webhooks/` |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/discord_hook/setup . The page title is "Set up Discord webhook".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make a webhook": do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Webhook address". Press "Save". The page goes to the next step.
6. Step "Check the connection": press "Check". See part 7.
7. Step "What works now": press "Done, back to Accounts and keys".

There is no "Try it" for this service.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "Discord webhook".
5. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Webhook address from Discord".
6. Under "What the account may be used for", "Publish posts" and "Upload media" are ticked. Leave them.
7. Press "Add the account". You read "The account is added. Its key is kept for the organization and is not shown again."

#### 6. The return address

None. This service has no sign-in and asks for no return address.

#### 7. Check that it works

- **Do not trust the button "Check" for this service.** It says "It does not work yet." also for a good address, because of a fault in the app (see part 8). Use a real post as the test.
- Organization: there is no test button.
- Real test of posting: open https://demo.worldofstatecraft.org/workspace/posts . In "Posts of", choose "You" or the organization. Press "New post". In "Account to post to", choose the account. Leave "Channel ID (only for a bot; a webhook needs none)" empty. Write the "Text". Set the "Publish time". Press "Check" (success: "The check found no problems."), then "Save the draft". Under "The queue by day", find the post and press "Approve". (A person who is not an officer of the organization sees "Ask for approval". An officer then approves.) When it is out, the post shows "Sent" and the link "See the post on the platform".

#### 8. Common errors

- "The service answered, but it does not know that path." after "Check": this is a fault in the app. The box adds a slash to the address and Discord then answers 404. Press "Skip this step" and send a test post.
- "The webhook is not a Discord webhook address. Paste the address Discord gave on the connections page.": copy the address again with "Copy Webhook URL".
- "Discord did not find this webhook. It may have been removed. Make a new one and paste it on the connections page.": make a new webhook.
- "The files are too large for this Discord server.": use a smaller file.

<a id="svc-discord_bot"></a>

### Discord bot (discord_bot)

#### 1. What it gives you

A bot of yours posts to the channels you choose. A bot of an organization can also give and take the roles of member levels. Work rows: W-0643 and W-0641 (posting), W-1106 (roles).

**For the roles, use path (b).** A bot saved on your own setup page cannot give roles.

#### 2. What you need before you start

- A Discord account.
- The right "Manage Server" on the Discord server, to add the bot.

#### 3. At the provider

1. Open https://discord.com/developers/applications?new_application=true and sign in. This link opens the form for a new application. (Without the form: open https://discord.com/developers/applications and press "New Application"; name not confirmed.)
2. Enter a name for the app. Press "Create".
3. In the menu at the left, press "Bot". Under "Token", press "Reset Token". Copy the token at once. Discord shows it once.
4. In the menu at the left, press "Installation".
5. Under "Default Install Settings", at "Guild Install", add the scope `bot`. A menu "Permissions" comes.
6. In "Permissions", choose "Send Messages". Add "View Channels" and "Attach Files" (these two names are not confirmed). For the roles of member levels, add "Manage Roles" too.
7. Go to "Install Link". Choose "Discord Provided Link". Copy the link. Open it in a new tab. Choose your server and press "Add to server".
8. To get the ID of a channel: in Discord open "User Settings" (the wheel), then "Advanced", and turn on "Developer Mode". Then press the channel with the right mouse button (on a phone: press and hold) and choose "Copy Channel ID". (Names not confirmed; the help page answered the desk with code 403.)

Another way for steps 4 to 7 is the page "OAuth2", "OAuth2 URL Generator" (not confirmed).

Help: https://docs.discord.com/developers/quick-start/getting-started (steps 1 to 7) and https://support.discord.com/hc/en-us/articles/206346498 (step 8; not opened by the desk).

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Bot token | Secret. Paste it yourself; the assistant never reads it. | Page "Bot" of the application, under "Token" |
| Channel ID | No | Discord: right mouse button on the channel, "Copy Channel ID" |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/discord_bot/setup . The page title is "Set up Discord bot".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make a bot": do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Bot token". Press "Save". The page goes to the next step.
6. Step "Check the connection": press "Check". See part 7.
7. Step "What works now": press "Done, back to Accounts and keys".

The setup page has no box for the channel ID. You type the channel ID in each post.

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=discord_bot . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "Send a message to a channel" with the boxes "Channel ID" and "Message". It sends at once. The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "Discord bot".
5. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Channel ID the bot posts to (a post can also name one)"; "Bot token".
6. Under "What the account may be used for", "Publish posts" and "Upload media" are ticked. For the roles of member levels, **tick "Give and take roles" too**. It is not ticked by itself.
7. Press "Add the account". You read "The account is added. Its key is kept for the organization and is not shown again."

To change this later: under the account, tick the use and press "Save the uses".

#### 6. The return address

None. This service has no sign-in and asks for no return address.

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered." (the page writes "It works." two times). The card "The connection" at the top of the page then shows "Connected".
- Organization: there is no test button for this account. The page only says "Uses a key." The first real post is the test (see below).
- Real test of posting: open https://demo.worldofstatecraft.org/workspace/posts . In "Posts of", choose "You" or the organization. Press "New post". In "Account to post to", choose the account. In "Channel ID (only for a bot; a webhook needs none)", type the channel ID. An organization account with a saved channel ID can leave it empty. Write the "Text". Set the "Publish time". Press "Check" (success: "The check found no problems."), then "Save the draft". Under "The queue by day", find the post and press "Approve". (A person who is not an officer of the organization sees "Ask for approval". An officer then approves.) When it is out, the post shows "Sent" and the link "See the post on the platform".

#### 8. Common errors

- "The service answered, but it refused the key or the password." after "Check": press "Reset Token" at Discord and paste the new token.
- "Enter the ID of the Discord channel the bot posts to.": the channel ID is missing in the post.
- "The bot cannot see this channel. Give the bot access to the channel at Discord.": add the bot to the channel permissions.
- "The bot lacks the permission to post in this channel. Give it the right to send messages and attach files.": do steps 4 to 7 of part 3 again.
- "Channel ID the bot posts to ... must be a number.": copy the ID, not the name.

<a id="svc-discord-roles"></a>

### Discord roles for member levels (guide discord-roles)

#### 1. What it gives you

A member of a level gets a role on the Discord server of the organization. When the level ends, the box takes the role back. Work row: W-1106.

#### 2. What you need before you start

- The Discord bot account of the **organization** (section "Discord bot", path (b)), with "Give and take roles" ticked and with "Manage Roles" at Discord.
- You are the agent of the organization, or you manage its members.
- At least one membership level. To make one: open https://demo.worldofstatecraft.org/organizations/mine , go to the organization, open the line "Levels: make one, move a member", fill in "Name of a new level" and press "Make the level".
- At least one member on that level. Use the same line to move a member.

#### 3. At the provider

The names in the Discord app (steps 2, 3 and 5 to 8) are not confirmed: the help page of Discord answered the desk with code 403.

1. Open https://discord.com/app and your server.
2. Press the name of the server, then "Server Settings", then "Roles".
3. Make the role for the level, for example Supporter, when it does not exist.
4. Pull the role of the bot **above** the role it must give. The role of the bot has the name of the bot. Discord says that a bot gives only roles that are lower than its own highest role: https://docs.discord.com/developers/topics/permissions
5. Turn on "Developer Mode": "User Settings" (the wheel), then "Advanced".
6. Server ID: press the picture of the server with the right mouse button (on a phone: press and hold). Choose "Copy Server ID".
7. Role ID: in "Server Settings", "Roles", press the role with the right mouse button. Choose "Copy Role ID" (it can be "Copy ID").
8. User ID: each member presses their own name with the right mouse button and chooses "Copy User ID". The page of Statecraft says the same under the box "Your Discord user ID". Help: https://support.discord.com/hc/en-us/articles/206346498 (not opened by the desk).

No page of Statecraft shows the Server ID or the Role ID of the organization. You copy them at Discord.

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Server ID | No | Step 6 |
| Role ID, one for each level | No | Step 7 |
| Discord user ID, one for each member | No | Step 8. Each member enters their own |

#### 5. In Statecraft

This is **not** on the page of the organization. It is on the page "My organizations".

**The officer links a level to a role**

1. Open https://demo.worldofstatecraft.org/organizations/mine .
2. Find the organization in the card "My organizations". Do not press its name. Look at the lines under it.
3. Press the last line under the organization, "Discord role of your level". It opens. The name does not say so, but the form of the officer is in this line too.
4. Go past the box "Your Discord user ID" to the heading "The role of each level". Each level has its own box, with the name of the level at the top. If you read "The organization has no membership levels yet.", make a level first (part 2).
5. In "Server ID", paste the server ID.
6. In "Role ID", paste the role ID of this level.
7. In "Bot account", choose the bot account of the organization.
8. Press "Save the link". You read "Saved."
9. Do steps 5 to 8 for each level.

**Each member enters their own ID**

1. Open https://demo.worldofstatecraft.org/organizations/mine and open the line "Discord role of your level".
2. In "Your Discord user ID", paste the user ID.
3. Press "Save". An officer who is also a member does this too, for the first test.

The button "Link levels to Discord roles" in the same place starts a spoken guide of the same steps.

There is no path for a person alone. Levels belong to an organization.

#### 6. The return address

None. This service has no sign-in and asks for no return address.

#### 7. Check that it works

1. In "Discord role of your level", go to the end, under the line "Roles the box gave:". Press "Check now". Only an officer sees this button.
2. Success is a line such as "1 members checked. 1 roles given, 0 taken, 0 with a problem."
3. The member reads "You have the role of your level." after the page is loaded again.
4. In Discord, open the member. The role shows there.

#### 8. Common errors

They show under "Changes Discord refused", with the name of the member.

- "The organization has no Discord bot account yet. Add one on the organization page.": do path (b) of "Discord bot". A bot on your own setup page does not count.
- The bot shows as "(not allowed for roles)": open the organization, "Accounts and payments". Under the bot account, tick "Give and take roles" and press "Save the uses".
- "The bot lacks the permission. Give the bot the right "Manage Roles" and put its own role above this role.": do step 4 of part 3.
- "Discord did not find this server. Check the server ID, and that the bot is on the server." or "The bot cannot reach this server. Invite the bot to the server.": add the bot to the server.
- "Discord did not find this role. Check the role ID.": copy the role ID again.
- "This person is not on the Discord server.": the member must join the server first.
- "That role ID is the role of everyone on the server. Choose another role.": you pasted the server ID in "Role ID".
- "Discord refused the bot token. An officer adds the bot account again.": remove the account and add it with a new token. Then choose the new bot account at each level and press "Save the link".

<a id="svc-discord"></a>

### Discord account (discord)

#### 1. What it gives you

The box knows who you are at Discord and which servers you are in. **It cannot post and it cannot give roles.** For posts, use the webhook or the bot. Most people do not need this service.

#### 2. What you need before you start

- A Discord account.

#### 3. At the provider

1. Open https://discord.com/developers/applications and sign in.
2. Open the application of your bot. Or make a new one: open https://discord.com/developers/applications?new_application=true , enter a name and press "Create".
3. In the menu at the left, press "OAuth2".
4. Copy the "Client ID".
5. At "Client Secret", press "Reset Secret" (name from another guide). Copy the secret.
6. Go to "Redirects". Press "Add Redirect" (names from another guide). Paste the return address from part 6. Save the changes.

Help: https://docs.discord.com/developers/topics/oauth2

#### 4. The values to carry

| Value | Secret? | Where it is |
|---|---|---|
| Client ID | No | Page "OAuth2" |
| Client Secret | Secret. Paste it yourself; the assistant never reads it. | Page "OAuth2", after "Reset Secret" |

#### 5. In Statecraft

**(a) For a person**

1. Open https://demo.worldofstatecraft.org/connections/services/discord/setup . The page title is "Set up Discord account".
2. Step "Who will own it": press your own name (the line under it says "Saved here as your own connection."). Press "I did this, next".
3. Step "Before you start": read it. Press "I did this, next".
4. Step "Make an app at Discord": copy the box "Return address (redirect address)" with its Copy button. Do the provider steps in part 3. Come back and press "I did this, next".
5. Step "Enter the values": fill in, from top to bottom: "Client ID of your app"; "Client secret of your Discord application". Press "Save". The page goes to the next step.
6. Step "Sign in": press "Sign in to Discord account". Allow the access at Discord. You come back to this page and read "The account is connected."
7. Step "Check the connection": press "Check". See part 7.
8. Step "What works now": press "Done, back to Accounts and keys".

**Where the test calls are.** The setup page has no button for them. Open https://demo.worldofstatecraft.org/connections/services?open=discord . The card of the service is open at the top of the page. In it, go to the numbered step "Check that it works". Under the button "Test connection", press the line "Try it". It shows only after the values are saved. There: the button "Servers I am in". The answer lists each server with its "id". This is the Server ID. The answer shows below the buttons: "The service did it". Press "Show what the service answered" to read the values. An organization account has no such button.

**(b) For an organization** (you must be its agent, or hold the staff task "Outside accounts and credentials")

1. Open https://demo.worldofstatecraft.org/organizations/mine . Press the name of the organization.
2. In the row of links under its name, press "Accounts and payments". It is far to the right; slide the row on a phone. The address now ends in `?section=accounts`.
3. Find the card "Outside accounts of the organization". Go to its end: "Connect an account for the organization".
4. In "Service", choose "Discord account".
5. Under it you read "At the provider, register this return address:" and the address. It must be the address in part 6.
6. Fill in, from top to bottom: "Name of the account" (your own name for it, for example Main channel); "Client ID of your app"; "Client secret of your Discord application".
7. Under "What the account may be used for", only "Read the account" has a use.
8. Press "Add and sign in". Discord opens. Sign in with the account of the organization and allow the access.
9. You come back to the Overview of the organization and read "The account is connected for the organization." Press "Accounts and payments" again to see the account. If the sign-in did not finish, the account shows "Not signed in yet": press "Sign in to the account" under it.

An organization has no use for this account now. For posts choose "Discord webhook" or "Discord bot".

#### 6. The return address

Paste this at the provider, with no space and no slash at its end. It is the same for a person and for an organization:

```
https://demo.worldofstatecraft.org/connections/services/discord/oauth/callback
```

#### 7. Check that it works

- Person: on the setup page, in the step "Check the connection", press "Check". Success is a green line under the button: "It works. It works. The service answered." (the page writes "It works." two times). The card "The connection" at the top of the page then shows "Connected".
- Organization: open "Accounts and payments". On the card "Outside accounts of the organization", find the account in the list. Press "Test the account" under its name. Success is a line near the top of the card: "(name of the account) answered." The button shows only when the account is signed in.

#### 8. Common errors

- Discord says that the redirect is not valid: the address under "Redirects" is not exactly the one in part 6, or the changes were not saved.
- The bot token does not work here. This form needs the Client Secret.
- "The provider refused the request.": the client ID, the secret or the return address is wrong. Copy all three again and sign in again.
- "The sign-in at the provider did not match this request. Start again.": more than 10 minutes passed, or another tab was used. Press the sign-in button again.

---

## Group D: Money and search (Stripe, PayPal, dues, donations, Search Console, analytics)

Section numbers in this group count inside this group.

Names in **bold** are the exact words on the screen.
A secret is a value that you paste yourself. The assistant never reads it.
"(not confirmed)" means that the public help of the provider does not state that name or place.
The provider pages need a sign-in. Their names come from the public help of the provider. The help link is given with each part.

The pages of Statecraft are described one time, in ["Where things are in Statecraft"](#where-things-are) near the top of this document.

---

<a id="svc-stripe"></a>

### 1. Stripe in test mode

#### 1.1 What it gives you

People pay you by card on Stripe's own page. The money goes to your Stripe account. Work rows: W-0750, and W-1046, W-1104 and W-1105, which use it.

#### 1.2 What you need

- A Stripe account. Make one at https://dashboard.stripe.com/register
- For test mode: no bank account and no real card.
- For an organization: you must be its agent (the representative). A staff member cannot set up its payments.

#### 1.3 The two places you use

- Stripe: https://dashboard.stripe.com
- Statecraft: https://demo.worldofstatecraft.org/connections/payments (the page title is **Payments**)

Keep both open. You go from one to the other two times.

There is no return address (redirect URI) for Stripe, because Stripe has no sign-in here. Stripe needs a **webhook address**. Statecraft makes it for you in part C.

There is one Statecraft page for a person and for an organization. The section **Accounts and payments** of an organization does not have Stripe.

#### 1.4 Part A. At Stripe: get the test key

Stripe help: https://docs.stripe.com/sandboxes/dashboard/manage and https://docs.stripe.com/keys

1. Open https://dashboard.stripe.com
2. Click the account picker (the account name). Click **Switch to sandbox**.
3. Select a sandbox from the list. If there is none: click **Create sandbox**, type a name in **Name**, and click **Create sandbox**.
4. Look at the top of the page. A banner says that you are in a sandbox. Stay in this sandbox for all of part 1.
5. Open https://dashboard.stripe.com/apikeys
6. Find the secret key that starts with `sk_test_`. Stripe made it with the sandbox. Reveal it and copy it.

Do not copy the key that starts with `pk_`. Statecraft refuses it.

#### 1.5 Part B. In Statecraft: save the key

1. Open https://demo.worldofstatecraft.org/connections/payments
2. Find the card **Payments for**, near the top. Choose who receives the money:
   - for you: the card with your name. Its small text is **Payments come to you.**
   - for an organization: the card with the name of the organization. Its small text is **Payments come to the organization.**
   - The card **Payments for** is not there when you manage only your own payments.
3. Go down, past the card **Payment handles**, to the heading **Payment provider**. On the card **Stripe**, press **Guided setup**.
4. The guide has one thing on each step. **Do these steps at Stripe** has the steps of part A, each with its link.
5. The next step is **Enter the values**. In **Secret key**, paste the `sk_test_` key yourself. The assistant never reads it.
6. Press **Save and go on**.

You can also say "connect my Stripe" to the assistant. The guide keeps your place when you leave and come back.

#### 1.6 Part C. Copy the webhook address from Statecraft

1. The step **Now do these steps at Stripe** opens after the save. It has the steps of part D.
2. Copy the webhook address there. It has the form `https://demo.worldofstatecraft.org/pay/notice/` and then 48 letters and digits. Do not give it to other people.
3. Each of the four events of part D has its own **Copy** button.

#### 1.7 Part D. At Stripe: add the webhook

Stripe help: https://docs.stripe.com/webhooks (part "Create an event destination for your webhook endpoint").

1. In the same sandbox, open https://dashboard.stripe.com/webhooks
2. Click **Create an event destination**.
3. Select **Your account**.
4. For the payload format, choose **Snapshot**. Do not choose **Thin**, although Stripe recommends it. Statecraft reads the snapshot format only. When Stripe asks for an API version, keep the one that it shows.
5. Select these four event types:
   - `checkout.session.completed`
   - `checkout.session.async_payment_succeeded`
   - `invoice.paid`
   - `charge.refunded`
6. Select **Continue**. Select **Webhook endpoint** as the destination type. Click **Continue**.
7. In **Endpoint URL**, paste the address from part C.
8. Finish the form. The Stripe help does not give the name of the last button (not confirmed).
9. The settings page of the webhook opens. It shows a signing secret. Click **Reveal secret**. Copy the value that starts with `whsec_`.

#### 1.8 Part E. In Statecraft: save the signing secret

1. Go back to the tab of the guide. Press **I did these steps**.
2. In **Signing secret**, paste the `whsec_` value yourself. The assistant never reads it.
3. Press **Save and go on**.
4. The step **Test the connection** opens. Press **Test now**. It says that Stripe accepts the key, and what to do next. Part F tests the notices.

On the Payments page, the card **Stripe** then shows **Both values are saved**. The checkbox **Keep the payer's name when the provider sends it** is on that card. It is your choice.

#### 1.9 The values

| Value | Secret? | Where at Stripe | Where in Statecraft |
|---|---|---|---|
| Secret key `sk_test_...` | Yes. Paste it yourself; the assistant never reads it. | https://dashboard.stripe.com/apikeys | Guide, **Enter the values**, field **Secret key** |
| Webhook address | Keep it private | You paste it in **Endpoint URL** | Guide, **Now do these steps at Stripe** |
| Signing secret `whsec_...` | Yes. Paste it yourself; the assistant never reads it. | https://dashboard.stripe.com/webhooks , open the webhook, **Reveal secret** | Guide, **Enter the last value**, field **Signing secret** |

#### 1.10 Part F. Check that it works

The button **Test the key now** tests the key only. A test payment tests the rest.

1. On the Payments page, go down to the card **Pay buttons**. It is below the provider cards.
2. In **Name**, type `Test`. In **Amount**, type `5`. Choose the **Currency**. For **How often**, choose **One time**.
3. Press **Add pay button**. The page says **The pay button is added.**
4. The new button is in the list at the top of the card **Pay buttons**. It shows its address, `https://demo.worldofstatecraft.org/pay/...`. Press **Copy** and open the address in a browser.
5. Press **Continue to Stripe**.
6. On the Stripe page, use the test card `4242 4242 4242 4242`, a future date (for example 12/34) and any three digits. Do not use a real card. Test cards: https://docs.stripe.com/testing
7. You come back to Statecraft. Success is: **Thank you. The provider confirmed the payment.**
8. Go to the card **Payment reports** at the bottom of the Payments page (with the same owner under **Payments for**). The payment of 5 is in the table.
9. Check the webhook too, because steps 7 and 8 can work without it. At https://dashboard.stripe.com/webhooks select the webhook and then the tab **Event deliveries**. The event must say `Delivered`. Click the event to see the HTTP status code 200.

You can also use the guide. Press **Set up payments step by step** near the top of the Payments page, or open https://demo.worldofstatecraft.org/flows/take-payments . Its test button is **Look for it now**. Success is **A payment of 5.00 USD arrived. It is on the list of the payment reports.** (with your amount). When no payment notice arrived yet, it says so. Then do step 9.

#### 1.11 Common errors

| Message | Where | Fix |
|---|---|---|
| **A Stripe key starts with sk_ or rk_, then test_ or live_.** | The guide, after **Save and go on** | You pasted a different value. Copy the secret key, not the `pk_` key. |
| **A Stripe signing secret starts with whsec_.** | The guide, after **Save and go on** | Copy the value under **Reveal secret** of the webhook. |
| **Add the signing secret, or the box cannot read the provider's payment notices.** | Stripe card, line **Payment notices** | Do parts D and E. |
| **Stripe refused the request. The owner can check the key.** | The pay page, after **Continue to Stripe** | The key is wrong, ended, or has too few rights. Copy it again and save it in the guide, step **Enter the values**. |
| **Thank you. The payment was sent to the provider. The owner gets a report when the provider confirms it.** | The pay page, after the payment | Stripe did not confirm the payment yet. Look at **Payment reports** after a minute. |
| Stripe shows the code 400 in **Event deliveries** | Stripe | The signing secret is missing or belongs to a different webhook. Do part D, step 9 and part E again. |
| Stripe shows the code 404 in **Event deliveries** | Stripe | The address is wrong or the provider was disconnected. Copy the address of part C again. |
| Stripe says `Delivered`, but a monthly payment or a refund is not in the reports | Stripe | Make sure that the payload format is **Snapshot** and that all four events are selected. |

#### 1.12 Later: real money

Stripe help: https://docs.stripe.com/keys (part "Create a secret key").

1. Open https://dashboard.stripe.com/apikeys . Change from sandbox mode to live mode.
2. Click **Create secret key**.
3. On the screen **Choose how you'll use this key**, select the option for your own integration.
4. On the screen **Assign permissions to your key**, choose custom permissions. Give: write for Checkout Sessions, write for Subscriptions, read for Invoices.
5. On the screen **Name and review your key**, type a name. Click **Create key**.
6. Copy the key. A key with limited permissions starts with `rk_live_`. In live mode Stripe shows it one time only.
7. Make a new webhook in live mode (part D). It has its own signing secret.
8. In Statecraft, open the guide of Stripe again. Paste the new key at **Enter the values** and the new signing secret at **Enter the last value**. On the Payments page the line **Mode** changes to **Live**.

Do not press **Disconnect** for this change. After **Disconnect** the pay buttons stop working.

---

<a id="svc-paypal"></a>

### 2. PayPal in sandbox mode

#### 2.1 What it gives you

People pay you on PayPal's own page. The money goes to your PayPal account. In Statecraft, PayPal takes one-time payments only. Use Stripe for monthly or yearly payments. Work row: W-0750.

#### 2.2 What you need

- A PayPal account that can sign in at https://developer.paypal.com
- For real money: a PayPal Business account.
- For an organization: you must be its agent (the representative).

There is no return address (redirect URI) to enter. PayPal needs a webhook address, which Statecraft makes.

There is one Statecraft page for a person and for an organization: https://demo.worldofstatecraft.org/connections/payments

#### 2.3 Part A. At PayPal: get the two app values

PayPal help: https://developer.paypal.com/api/rest/

1. Open https://developer.paypal.com/dashboard/applications and sign in. The menu name of this page is **Apps & Credentials**.
2. Set the switch of the page to **Sandbox**, not **Live**. PayPal help: https://developer.paypal.com/disputes/set-up.md
3. Under **REST API apps**, open **Default Application**, or click **Create App** to make one.
4. Copy the client ID of the app.
5. Copy the client secret of the app.

#### 2.4 Part B. In Statecraft: save them

1. Open https://demo.worldofstatecraft.org/connections/payments
2. In the card **Payments for**, choose yourself or the organization (see 1.5, step 2).
3. Go down to the heading **Payment provider**, then to the card **PayPal**. Press **Guided setup**.
4. Go to the step **Enter the values**. The fields are in this order.
5. In **Client ID**, paste the client ID.
6. In **Mode**, choose **Sandbox**.
7. In **Client secret**, paste the secret yourself. The assistant never reads it.
8. Press **Save and go on**.
9. The step **Now do these steps at PayPal** opens. Copy the webhook address there. The two events of part C each have a **Copy** button.

#### 2.5 Part C. At PayPal: add the webhook

PayPal help: https://www.paypal.com/us/cshelp/article/what-are-webhooks-and-how-do-i-subscribe--ts2306

1. Go back to the same app at https://developer.paypal.com/dashboard/applications
2. Go down to the webhooks part of the app.
3. Click **Add Webhooks**. (The dashboard can write **Add Webhook**.)
4. Paste the address from Statecraft as the URL.
5. Select two event types. The dashboard can show them in plain words (not confirmed):
   - `PAYMENT.CAPTURE.COMPLETED`
   - `PAYMENT.CAPTURE.REFUNDED`
6. Click **Save**.
7. The webhook is now in the list of the app. Copy its webhook ID. It has capital letters and digits only. PayPal says that the ID is where the events of the webhook address are set, in the settings of the app: https://developer.paypal.com/api/rest/webhooks/rest.md . The exact place on the page is not confirmed.

#### 2.6 Part D. In Statecraft: save the webhook ID

1. Go back to the tab of the guide. Press **I did these steps**.
2. Paste the ID in **Webhook ID**. Press **Save and go on**.
3. At **Test the connection**, press **Test now**.

#### 2.7 The values

| Value | Secret? | Where at PayPal | Where in Statecraft |
|---|---|---|---|
| Client ID | No | The page of the app | Guide, **Enter the values**, **Client ID** |
| Client secret | Yes. Paste it yourself; the assistant never reads it. | The page of the app | Guide, **Enter the values**, **Client secret** |
| Webhook address | Keep it private | You paste it when you add the webhook | Guide, **Now do these steps at PayPal** |
| Webhook ID | Statecraft keeps it sealed. Paste it yourself. | The webhook in the app (place not confirmed) | Guide, **Enter the last value**, **Webhook ID** |

#### 2.8 Check that it works

The button **Test the key now** tests the app values only. A test payment tests the rest.

1. At PayPal, open https://developer.paypal.com/dashboard/accounts (menu **Testing Tools**, then **Sandbox Accounts**).
2. Find the personal test account. Click **⋮**, then **View/Edit Account**. It shows the test email and the password.
3. In Statecraft, make a pay button as in 1.10, steps 1 to 4. When Stripe and PayPal are both connected, the field **Provider** is first in the form. Choose **PayPal**. For **How often**, choose **One time**.
4. Open the address of the button. Press **Continue to PayPal**. Sign in with the personal test account and pay.
5. Success is **Thank you. The provider confirmed the payment.** The payment is also in the card **Payment reports**.

#### 2.9 Common errors

| Message | Fix |
|---|---|
| **Enter the client id of your PayPal app.** | The client ID is empty or not complete. Copy it again. |
| **Enter the client secret of your PayPal app.** | The secret field was empty at the first save. Paste the secret. |
| **That does not look like a PayPal client secret.** | Copy the secret again, with no spaces. |
| **A PayPal webhook id is capital letters and digits.** | You pasted the address. Copy the ID of the webhook. |
| **PayPal refused the app details. The owner can check them.** (on the pay page) | The two values are not from the same app, or **Mode** is wrong. Sandbox values need **Sandbox**. |
| **This provider takes one-time payments only here.** | Choose **One time**, or use Stripe. |

---

<a id="svc-btcpay"></a>

### 2b. BTCPay Server

People pay you in Bitcoin, or in another coin that your store takes. The coins go to your own wallet. Work row: W-1117.
Nobody has tried this with a real server yet. The steps come from the public help of BTCPay: https://docs.btcpayserver.org/

You need your own BTCPay Server, or an account on a server of a person you trust. Its address starts with `https://`. The store on it has your wallet.

1. At BTCPay, open **Account**, **Manage Account**, **API Keys**, then **Generate Key**.
2. Select only **View invoices** and **Create an invoice**. At each one, click **Select specific stores** and choose the same store. Statecraft refuses a key that can do more.
3. In Statecraft, open https://demo.worldofstatecraft.org/connections/payments . On the card **BTCPay Server**, press **Guided setup**.
4. Save **Address of your server** and **API key**. Then copy the webhook address.
5. At your store in BTCPay, open **Settings**, **Webhooks**, **Create Webhook**. Paste the address. Select only the event **An invoice has been settled**. Copy the secret.
6. In Statecraft, paste it in **Webhook secret** and save. Press **Test now**.
7. Make a pay button and pay it once. The payment is in **Payment reports** one time, when BTCPay counts it as settled.

A refund at BTCPay does not change the payment reports, because BTCPay sends no notice about it. There are no monthly or yearly payments with BTCPay here.

---

<a id="svc-mollie"></a>

### 2c. Mollie

People pay you with the ways to pay that are usual in Europe. The money goes to your Mollie account. Work row: W-1117.
Nobody has tried this with a real account yet. The steps come from the public help of Mollie: https://docs.mollie.com/reference/authentication

1. Open https://my.mollie.com/dashboard/ , then **Developers**, then **API keys**. Copy the **Test API key**.
2. In Statecraft, open https://demo.worldofstatecraft.org/connections/payments . On the card **Mollie**, press **Guided setup**. Save the key. Press **Test now**.
3. Make a pay button and pay it once. In test mode, Mollie shows a page where you choose **Paid**.
4. Look at **Payment reports**. The payment is there one time.

You make no webhook at Mollie. Statecraft gives Mollie the address with each payment. A box that does not open from the internet gets no notice. It asks Mollie when the payer comes back.
For real money, save the **Live API key** over the test key. Mollie takes one-time payments only here.

---

<a id="svc-dues"></a>

### 2d. Outside money: SimpleFIN (banks, most of them in the United States)

Nobody has tried this with a real account yet. The steps come from the public text of SimpleFIN: https://www.simplefin.org/protocol.html

1. Open https://bridge.simplefin.org/ , sign in and connect your bank there.
2. Make a setup token at https://bridge.simplefin.org/simplefin/create and copy it. A token works one time.
3. In Statecraft, open **Settings**, **Outside money**. Press **Connect SimpleFIN**, paste the token and save it.
4. Open **Outside money** again. The balances and transactions show after the first read. Press **Read now** to read again.
5. To stop, press **Disconnect** and say what happens with the copies. Then end the access at SimpleFIN too.

To try it with no bank: SimpleFIN shows a demo token at https://beta-bridge.simplefin.org/info/developers . Paste it in step 3. Press **Read now** two times. The number of transactions must stay the same.

### 2e. Outside money: Enable Banking (banks in Europe)

Nobody has tried this with a real account yet. The steps come from the public text of Enable Banking: https://enablebanking.com/docs/

Only a person can connect it, for the own accounts. The box needs an address with `https://`.

1. At https://enablebanking.com/cp/applications add an application. Choose **Production** and a key made in the browser. The browser saves a file that ends in `.pem`.
2. Paste the return address that the guide in Statecraft shows. It ends in `/connections/outside-money/approved`.
3. Activate the application by linking your own accounts.
4. In Statecraft, open **Settings**, **Outside money**. Press **Connect Enable Banking**. Enter the application ID and choose the key file.
5. On **Outside money**, press **Add a bank**, choose the country and the bank, and approve at the bank. The page shows when the approval ends.

The box refuses an application that may start payments.

### 2f. Outside money: Coinbase (an exchange)

Nobody has tried this with a real account yet. The steps come from the public text of Coinbase: https://docs.cdp.coinbase.com/coinbase-app/authentication-authorization/api-key-authentication

1. Open https://portal.cdp.coinbase.com/api-keys/secret and press **Create API key**.
2. Open the restrictions and leave only **View** on. **Trade** and **Transfer** stay off.
3. Open the advanced settings and choose **ECDSA** as the signature algorithm. The other kind does not work here.
4. Create the key. Copy its name and download the key file.
5. In Statecraft, open **Settings**, **Outside money**. Press **Connect Coinbase**. Enter the name and choose the key file.

The box refuses a key that can trade or transfer. It asks again before each read, and deletes a key that got such a right later.

### 2g. Outside money: Kraken (an exchange)

Nobody has tried this with a real account yet. The steps come from the public text of Kraken: https://support.kraken.com/articles/how-to-create-an-api-key-on-kraken-pro

1. On Kraken Pro, open **Settings**, **API** and press **Create API key**.
2. Switch on **Query Funds** and **Query Ledger Entries**. Leave every other permission off.
3. Press **Generate key**. Kraken shows an API key and a private key.
4. In Statecraft, open **Settings**, **Outside money**. Press **Connect Kraken**. Enter both.

The box refuses a key with any right to deposit, withdraw, earn, or make or cancel orders.
The box reads both exchanges one time each day, and when you press **Read now**. When you disconnect, also delete the key at the exchange.

### 3. Dues of members and member links

#### 3.1 What it gives you

Each level of an organization has a price. A member pays it on the page of the provider. A member can also invite people with their own link. Work rows: W-1104 (prices) and W-1105 (links).

#### 3.2 What you need

- An organization where you are an officer. To set a price you must be its agent (the representative).
- Stripe or PayPal connected **for the organization**, not for you. Do part 1 and choose the organization in the card **Payments for**.
- Stripe when the dues repeat each month or year.

There is nothing more to do at Stripe or PayPal. There is no return address, and there is no new secret.
This is for organizations only. There is no path for a person.

#### 3.3 Where the tools are

1. Open https://demo.worldofstatecraft.org/organizations/mine
2. Find your organization in the list. Do not open it. The tools are closed lines below its name, on this page. Press a line to open it.
3. Each member sees: the membership card, **My dues**, **Invite others by my link**, and the seats line.
4. An officer sees also, below them: **Levels: make one, move a member**, **Levels: lock, cost and badge**, **Prices of the levels**, and two more lines.

#### 3.4 Make a level

1. Open the line **Levels: make one, move a member**.
2. In **Name of a new level**, type a name, for example `Supporter`.
3. Press **Make the level**. Success is **The level Supporter is there now.**

#### 3.5 Give the level a price

1. On the same page, open the line **Prices of the levels**.
2. Find the box with the name of the level.
3. In **Payment provider**, choose the provider. This field shows only when the organization has two providers.
4. For a fixed price: type it in **Price**.
5. For a free amount: select **The member chooses the amount**. Then fill in **Lowest amount (you can leave this empty)** and **Amounts to offer**.
6. Choose the **Currency** and **How often it is paid**.
7. For a different price in one place: type the place in **Add a price for a place**, press **Search**, press the place in the list, and type its price in the new field.
8. Press **Save the price**. Success is **The price of Supporter is saved.**

#### 3.6 A member pays

1. The member opens https://demo.worldofstatecraft.org/organizations/mine
2. The member opens the line **My dues** below the organization.
3. A member with no level chooses one in **Level you pay for**.
4. The member presses **Pay my dues**. The page of the provider opens.
5. Success on this line is **Your dues are paid until** and a date, or **Your dues are paid.** for a one-time price.

A person pays only after the organization accepts them as a member.

#### 3.7 Member links

1. The officer opens https://demo.worldofstatecraft.org/organizations/mine , then the line **Invite others by my link**.
2. The officer selects **Each member may make a link that invites others**.
3. A member opens the same line and presses **Make my link**.
4. The line shows the field **My link** and a QR code. The member sends the link to a person.
5. The person opens it and asks to join. An officer accepts the person. The person pays the dues.

#### 3.8 Check that it works

- The member sees in the line **Invite others by my link** how many people joined and how many paid. The officer sees a table with **Member**, **Joined** and **Paid dues**.
- On https://demo.worldofstatecraft.org/connections/payments , with the organization chosen in **Payments for**, the card **Payment reports** shows the payment with the kind **Membership dues**.

#### 3.9 Common errors

| Message | Fix |
|---|---|
| **The organization has no payment provider yet.** | Press **Connect a payment provider** beside it. The Payments page opens with your own name. Choose the organization in **Payments for** first. Then do part 1. |
| **This organization has no levels.** | Do 3.4 first. |
| **Only a person who acts for the money of the organization sets a price.** | Only the agent of the organization can set a price. |
| **You pay after the organization accepts you as a member.** | An officer accepts the request first. |
| **There is nothing to pay here.** | The level has no price, or you are not an active member. |
| **This organization has not switched on links for its members.** | The officer does 3.7, step 2. |

---

<a id="svc-donation"></a>

### 4. The donation block of a site

#### 4.1 What it gives you

A page of your site shows a donation button, a goal with a bar, and a chart of the gifts. Work row: W-1046.

#### 4.2 What you need

- A site at https://demo.worldofstatecraft.org/settings/sites (the page title is **My site**)
- Stripe or PayPal connected for **the same owner** as the site. A site of an organization needs a button of that organization.

There is nothing more to do at the provider. There is no return address, and there is no new secret.
The steps are the same for a person and for an organization. Only the owner that you choose is different.

#### 4.3 Make the donation button

1. Open https://demo.worldofstatecraft.org/connections/payments
2. In the card **Payments for**, choose the owner of the site.
3. Go down to the card **Pay buttons**. In **Name**, type for example `Donate`.
4. Select the checkbox **This is a donation. The giver chooses the amount.** It is below **Name**. Without this, the site does not find the button. The guide calls this 'the kind "Gift"'. There is no field with that name.
5. In **Amounts to offer**, type up to six amounts with a space between them, for example `10 25 50`.
6. **Lowest amount** can stay empty.
7. Choose **Currency** and **How often**.
8. Press **Add pay button**. The button in the list shows the mark **Donation**.

#### 4.4 Put the block on the site

1. Open https://demo.worldofstatecraft.org/settings/sites
2. Find the card of the owner. Press **Edit the site**. When there is no site, type **Title of the site** and **Name in the address**, and press **Make the site**.
3. In the card **Edit a page**, choose the page in the field **Page**.
4. At the end of the list of blocks, in **Kind of block**, choose **Donation with a goal and a chart**. Press **Add the block**.
5. In the new block, choose your button in **Donation button**.
6. **Goal**, **First day** and **Last day** can stay empty. **Show the gifts by month** switches the chart on.
7. Press **Save the page**.
8. In the card **Publish**, press **Publish**, or **Publish the changes** for a site that is public already.

#### 4.5 Check that it works

1. In the card **Publish**, press the address after the words **Visitors open it at**.
2. Press an amount in the donation block. Pay with the test card of 1.10.
3. Load the page of the site again. The bar and the chart show the gift.
4. On the Payments page, the card **Payment reports** shows the kind **Donation**.

#### 4.6 Common errors

| Message | Fix |
|---|---|
| **The owner of this site has no donation button yet. Add one on this page:** | Do 4.3 for the owner of the site. |
| **Choose a donation button of the owner of this site. Make one on the Payments page.** | The block has no button, or the button belongs to another owner. |
| **Write the goal as a number, for example 5000.** | Remove letters and money signs from the goal. |
| **The last day is not before the first day.** | Correct the two days. |

---

<a id="svc-search_console"></a>

### 5. Google Search Console

#### 5.1 What it gives you

The editor of your site shows how often people saw your site in Google and what they typed. The box can only read. Work row: W-1107.

#### 5.2 What you need

- A Google account.
- A published site in Statecraft.
- A **domain of your own** on that site, for example `www.example.org`, with the state verified. An address such as `demo.worldofstatecraft.org/site/...` gives no figures.
- A project in Google Cloud. You make one in part C.

To set the domain: open https://demo.worldofstatecraft.org/settings/sites , press **Edit the site**, go down to the card **Your own domain** (near the bottom), type the **Host name**, press **Add the host name**, make the records that the card shows at your domain company, and press **Check**.

There are two jobs. Job one proves to Google that the site is yours (parts A and B). Job two lets the box read the figures (parts C to F).

#### 5.3 Part A. At Google: add the site

Google help: https://support.google.com/webmasters/answer/34592 and https://support.google.com/webmasters/answer/9008080

1. Open https://search.google.com/search-console/welcome
2. When you are in Search Console already: open the property selector, select **+ Add property**, then **Website property**.
3. Choose the **URL-prefix property**. Type the full address of your domain, for example `https://www.example.org/`.
4. For the proof, choose the method **HTML tag**.
5. Copy the whole tag. It contains `google-site-verification`. It is not a secret.
6. Do not press **Verify** yet. Leave the page open, or press **Verify later**.

A **Domain property** also works. It uses a DNS record at your domain company, not the tag. Then you can go directly to part C after Google verifies it.

#### 5.4 Part B. In Statecraft: put the mark on the site

1. Open https://demo.worldofstatecraft.org/settings/sites and press **Edit the site**.
2. Go down to the card **Search services**. It is near the bottom, above the card **Your own domain**.
3. In **Mark of Google Search Console** (the first field), paste the tag.
4. Press **Save the marks**. The page says **Saved. Publish the site to put the marks on the front page.**
5. Go up to the card **Publish** and press **Publish the changes** (or **Publish**).
6. Look at the card **Search services** again. Below the field it must say **This mark is on the front page now.**
7. Go back to Google and press **Verify**.

#### 5.5 Part C. At Google Cloud: make the app

Google help: https://developers.google.com/workspace/guides/configure-oauth-consent and https://support.google.com/cloud/answer/15549257

1. Turn on the API. Open https://console.cloud.google.com/apis/library/searchconsole.googleapis.com (link not confirmed: it opens a Google sign-in). Choose or make a project at the top. On the page of the **Google Search Console API**, click **Enable**. Another way: open the API Library at https://console.developers.google.com/apis/library , search for Search Console, select the API, and click **Enable**.
2. Open https://console.developers.google.com/auth/branding . When the page says **Google Auth platform not configured yet**, click **Get Started** and fill in:
   - **App name** and **User support email**, then **Next**
   - **Audience**: select **External**, then **Next**
   - **Contact Information**: your email address, then **Next**
   - select **I agree to the Google API Services: User Data Policy**, click **Continue**, then **Create**
3. Open https://console.developers.google.com/auth/audience (menu **Audience**). Under **Test users**, click **Add users**. Type the Google account that has Search Console. Click **Save**.
4. Open https://console.cloud.google.com/auth/clients (menu **Clients**). Click **Create client**.
5. For the application type, choose **Web application**.
6. Under **Authorized redirect URIs**, press **Add URI** and add this address exactly:

   `https://demo.worldofstatecraft.org/connections/services/search_console/oauth/callback`

7. Click **Create**. Copy the **Client ID**. Copy the client secret now, because Google shows it in full one time only.

While the app has the status **Testing**, Google ends the sign-in after seven days. Then you sign in again (5.7, step 7). To stop this, use **Publish app** on the Audience page. Google can ask for a verification of the app.

#### 5.6 The values

| Value | Secret? | Where at Google | Where in Statecraft |
|---|---|---|---|
| Tag of the site | No | Search Console, method **HTML tag** | Site editor, card **Search services**, **Mark of Google Search Console** |
| Client ID | No | https://console.cloud.google.com/auth/clients , your client | Setup page, step **Enter the values**, **Client ID** |
| Client secret | Yes. Paste it yourself; the assistant never reads it. | Shown one time when you make the client | Setup page, step **Enter the values**, **Client secret** |
| Return address | No | You paste it under **Authorized redirect URIs** | Setup page, step **Make an app at Google**, **Return address (redirect address)** |

The return address is: `https://demo.worldofstatecraft.org/connections/services/search_console/oauth/callback`

#### 5.7 Part D. In Statecraft: connect the account (for a person)

Use this path also for the site of an organization (see 5.8).

1. Open https://demo.worldofstatecraft.org/connections/services/search_console/setup . The page title is **Set up Search figures (Google Search Console)**. It shows one step at a time. The line **Step 1 of 7** counts them.
2. Step **Who will own it**: choose the card with your name. Its small text is **Me · Saved here as your own connection.** Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Make an app at Google**: compare **Return address (redirect address)** with the address that you gave Google. The button **Open the Search figures (Google Search Console) console** opens Google Cloud. Press **I did this, next**.
5. Step **Enter the values**: paste the client ID in **Client ID**. Paste the secret yourself in **Client secret**. The assistant never reads it.
   You can leave **Site in Search Console** empty. Then the box takes the site with the same domain.
6. Press **Save**. The page goes to the next step.
7. Step **Sign in**: press **Sign in to Search figures (Google Search Console)**. Google opens in the same tab. Choose the Google account that has the site. Allow the access.
8. You come back to the setup page. The top of the page says **The account is connected.**

#### 5.8 For an organization

The organization path is there, but it does not give figures to a site.

- Where it is: https://demo.worldofstatecraft.org/organizations/mine , open your organization, section **Accounts and payments** (address form `/organizations/<code>?section=accounts`), card **Outside accounts of the organization**, part **Connect an account for the organization**. The field **Service** offers **Search figures (Google Search Console)**. The button is **Add and sign in**. The check there is **Test the account**.
- Why not to use it: the site editor shows only the connections of the person who edits. It cannot choose an account that is saved for the organization.

Do this:

1. A person who edits the site of the organization does 5.7 with their own name.
2. That person does part E on the site of the organization.
3. When that person no longer edits the site, the figures stop. Another editor then does the same steps.

#### 5.9 Part E. Choose the account for the site

1. Open https://demo.worldofstatecraft.org/settings/sites and press **Edit the site**.
2. Go down to the card **Search services**, then to its second part, **Search figures**.
3. In **Search data connection**, choose your connection.
4. Press **Save**. The page says **Saved.**
5. The button **Copy the figures now** shows after the save. Press it.

When the part says **You have no search data connection yet.**, press **Connect your account** and do 5.7 first.

#### 5.10 Check that it works

- The connection: on the setup page (5.7), step **Check the connection**, press **Check**. Success is **It works. The service answered.**
- The figures: after **Copy the figures now**, the card **Search services** shows **Clicks**, **Views** and the table **The top queries of the last 28 days**. A new site has no figures for the first days. The box copies them again each day.
- The list of your sites at Google (the action **My sites**): this is not on the setup page. Open https://demo.worldofstatecraft.org/connections/services . In the list **Your accounts**, find **Search figures (Google Search Console)** and press **Manage**. The service opens with numbered steps. Go to the step **Check that it works**. Open the line **Try it**. Press **My sites**. The result shows below the button: the name **My sites** and the mark **The service did it**. Open **Show what the service answered** to read the list. This works only for your own connection, not for an account of an organization. The same list is at https://search.google.com/search-console in the property selector.
- The guide: https://demo.worldofstatecraft.org/flows/site-search , or the button **Set up the search figures** in the card **Search services**. Its test button is **Read the figures now**.

#### 5.11 Common errors

| Message | Fix |
|---|---|
| Google: `redirect_uri_mismatch` | The address in 5.5, step 6 is not exactly the same. Correct it. Google can need 5 minutes to a few hours. |
| Google: "Meta tag not found/in the wrong location" | The site was not published after you saved the mark. Press **Publish the changes**, then **Verify**. |
| **That is not a verification mark of Google. Paste the tag that Google Search Console shows under "HTML tag", or the value of its content.** | Copy the tag of the method **HTML tag** again. |
| **The provider did not approve the connection.** | You refused the access, or your account is not a test user. Do 5.5, step 3, then sign in again. The words after **The provider said:** are from Google. |
| **The provider refused the request.** | The client secret is wrong. Make a new one at Google and paste it again in the step **Enter the values**. |
| **The sign-in at the provider did not match this request. Start again.** | Press the sign-in button again and finish in the same tab. |
| Check says **The service answered, but it refused the key or the password...** | Make sure that the Search Console API is on (5.5, step 1). Then sign in again. |
| Check says **No account is signed in, or the provider ended the sign-in...** | Go to the step **Sign in** and press **Sign in again**. In **Testing**, Google ends the sign-in after seven days. |
| **This site has no verified host name of its own. A search service keeps figures for a site with its own host name.** | Set your own domain (5.2). |
| **The search service has no verified site for a host name of this site. Add the site there and verify it first.** | Verify the same host name at Google (parts A and B), with the same Google account. |
| **The person who connected the search service no longer edits this site. An editor chooses a connection again.** | An editor of the site does 5.7 and 5.9. |

Bing: the same card has the field **Mark of Bing Webmaster Tools**. Get the tag at https://www.bing.com/webmasters with the method **HTML Meta Tag** (link and name from the Statecraft page; not confirmed at Bing). There are no figures from Bing.

---

<a id="svc-site_analytics"></a>

### 6. Site analytics (Google Analytics)

#### 6.1 What it gives you

Google Analytics counts the visits to the public pages of your site. The counts are in your Google account, not in Statecraft. Work row: W-0748.

#### 6.2 What you need

- A Google account.
- A published site in Statecraft.
- In an Analytics account that exists already: the role **Editor** or above for the property.

There is no secret, no sign-in and no return address.

#### 6.3 At Google

Google help: https://support.google.com/analytics/answer/9304153 and https://support.google.com/analytics/answer/9539598

1. Open https://analytics.google.com
2. First time: click **Start Measuring**. Make an account and a property. Follow **Next** and **Create**.
3. Open **Admin**. Under **Data collection and modification**, click **Data streams**.
4. When there is no stream for your site: click **Add stream**, then **Web**. Type the address of your site and a stream name. Click **Create stream**.
5. Click the name of the stream.
6. Under **Stream details**, copy the **Measurement ID**. It starts with `G-`.

You do not install a tag. Statecraft puts it on the pages.

#### 6.4 The value

| Value | Secret? | Where at Google | Where in Statecraft |
|---|---|---|---|
| Measurement ID, for example `G-ABC123XYZ` | No | **Admin**, **Data streams**, your stream, **Stream details** | Setup page, step **Enter the values**, **Measurement ID** |

#### 6.5 In Statecraft: save the ID (for a person)

1. Open https://demo.worldofstatecraft.org/connections/services/site_analytics/setup . The page title is **Set up Site analytics (Google Analytics)**. It shows one step at a time.
2. Step **Who will own it**: choose the card with your name. Press **I did this, next**.
3. Step **Before you start**: press **I did this, next**.
4. Step **Find your measurement id**: press **I did this, next**.
5. Step **Enter the values**: paste the ID in **Measurement ID**. Press **Save**.
6. Step **Check the connection**: press **Check**. The check reads the form of the ID and refuses a wrong form. It does not ask Google. Section 6.8 is the real test.

#### 6.6 For an organization

There is no organization path for this service. The section **Accounts and payments** of an organization does not offer it. On the setup page, the organization card says **An organization cannot connect this service yet.**

Do this: a person who edits the site of the organization does 6.5 with their own name. Then that person does 6.7 on the site of the organization. When that person no longer edits the site, the counting stops.

#### 6.7 Choose it for the site

1. Open https://demo.worldofstatecraft.org/settings/sites and press **Edit the site**.
2. Go down to the card **Analytics**. It is below the card **Title, description and look**.
3. In **Analytics account**, choose your connection.
4. Press **Save** in this card.
5. Success is the mark **The public pages load your analytics tag.** in this card. You do not have to publish again.

#### 6.8 Check that it works

1. Open a private browser window. Do not sign in to Statecraft in it. The site does not count a visitor who is signed in to this box.
2. Open the public address of your site in that window.
3. Open https://analytics.google.com and the **Realtime** report (name not confirmed). Your visit is there. Google can need some minutes for a new stream.

#### 6.9 Common errors

| Message or problem | Fix |
|---|---|
| The name in the field **Analytics account** ends with **(the measurement id is not valid)** and you cannot choose it | You saved a different number, for example a stream ID. Open the setup page (6.5) again and paste the Measurement ID. It starts with `G-`. |
| **You have not connected an analytics account.** | Press **Connect one**, or do 6.5 with the same Statecraft account that edits the site. |
| No visit in Realtime | Use a private window. Turn off an ad blocker. Wait some minutes. |

---

<a id="svc-trepstar"></a>

### 7. TrepStar (toolkits of a site)

#### 7.1 What it gives you

TrepStar makes discs and USB sticks and sends each parcel to one address. A site of your box orders a toolkit for a person who asked for one. The state of the order and the tracking code come back. Work row: W-1050.

The public document of TrepStar names discs and USB sticks. It names no book. For a printed book, use the list for a print shop (7.7).

#### 7.2 What you need

- An account at TrepStar.
- One product in that account: your toolkit.
- A site in Statecraft with a form for toolkit requests and a place field.
- Money in the TrepStar account before the first real order. An order in an account with no money waits there. Test orders need no money.

#### 7.3 At TrepStar

TrepStar help: https://www.trepstar.com/http-gateway-api.asp and https://www.trepstar.com/automate-integrate-ordering.asp

1. Open https://www.trepstar.com and sign in.
2. Make your toolkit as a product. Write down the number beside its title.
3. Open the account settings. Go to the end of the page.
4. Make the API key, or show the one you have. Copy it.

The names of the buttons are not confirmed. Nobody opened an account for this page.

#### 7.4 The values

| Value | Secret? | Where at TrepStar | Where in Statecraft |
|---|---|---|---|
| API key | Yes | Account settings, at the end | Setup page, step **Enter the values** |
| Product number | No | Beside the title of the product | Page **Toolkits**, **Product number** |

#### 7.5 In Statecraft

1. Open https://demo.worldofstatecraft.org/connections/services/trepstar/setup and follow the steps. Paste the key. Press **Check**. The check asks for an order that does not exist. It orders nothing.
2. Open https://demo.worldofstatecraft.org/settings/toolkits . Go to the card that says how the toolkits are made.
3. Choose TrepStar. Choose your connection. Write the number of the product. Leave the orders on test. Save.

The guide https://demo.worldofstatecraft.org/flows/toolkit-printing takes you through the same steps by voice or on the screen.

#### 7.6 Check that it works

1. Approve one request on the page **Toolkits**. Correct its parcel address when a part is missing.
2. Order it as a test. TrepStar shows the test order in your account. Nothing is made and nothing is billed.
3. Switch real orders on when the test order is right. Each real order asks you one more time.

The box asks TrepStar for the state of open orders one time each hour. When the parcel leaves, the request goes to **Sent**.

#### 7.7 With no print service

Choose the list as a file, or the list by email to one print shop. Each approved request with a whole address is on the list one time.

#### 7.8 For an organization

A person who edits the site of the organization connects with their own name. When that person no longer edits the site, the orders stop. Another editor then chooses a connection.

#### 7.9 Common errors

| Message | Fix |
|---|---|
| **TrepStar refused the key.** | Copy the API key again. It is not your password. |
| **That product number is not in the TrepStar account of this key.** | Copy the number beside the title of the product. |
| **The parcel address is not complete.** | Correct the address in the request. The United States and Canada need a state or province. |
| **This part of the address is too long** | Write a shorter address of up to 100 letters. The box never cuts an address by itself. |
| An order was cancelled at TrepStar | Press **Free this request again** and confirm it. Do this only when the order is cancelled there. If not, two parcels are paid. |
| The order waits for money | Put money in the TrepStar account. The order then goes on. Do not order again. |

---

<a id="svc-docuseal"></a>

### 8. DocuSeal (signatures)

#### 8.1 What it gives you

People sign an agreement or a document of an organization on their phone. The signed PDF and its audit trail come back to the box. Work row: W-1115.

Signing inside Statecraft works without DocuSeal, as before.

#### 8.2 What you need

- DocuSeal in one of three places: the signing program of this box, another computer of yours, or the paid service at docuseal.com.
- The administrator account of that DocuSeal. You make it yourself, in DocuSeal.
- A name for the program, for example `docuseal.home.example.org`, when phones outside your home open the links.

#### 8.3 Turn it on (the owner of the box)

1. Open https://demo.worldofstatecraft.org/node/signing and press **Turn on**. The first start downloads the program and takes some minutes. It needs about 1.1 GB of disk (measured for version 2.3.5) and about 220 MB of memory.
2. Save the name. It must start with `docuseal.`. Press **Add it to the tunnel** when this box made its tunnel itself. For a tunnel you made at the provider, add a public hostname there with the service `http://nginx:80`.
3. Press **Check the name**.
4. Press **Open DocuSeal**. Make the administrator account. For **App URL**, give the address of the program, for example `https://docuseal.home.example.org`.

Only the owner of the box reaches the pages of the administration. A signer reaches the page of the link and nothing else.

#### 8.4 In DocuSeal

DocuSeal help: https://www.docuseal.com/docs/api

1. Open **Settings**, then **API**.
2. Copy the **X-Auth-Token**.
3. For the free edition: download the signature sheet at https://demo.worldofstatecraft.org/signatures/sheet.pdf . In DocuSeal, select **Upload** and give it that page. Do not rename the file: the app knows its sheet by the name. A paid key does not need this step.
4. Optional, for faster news: open **Settings**, then **Webhooks**. Add the address `http://nginx/signing/webhook`. Add a secret with the name `X-Statecraft-Signing` and the value from the page Signing program. Without it, the box asks DocuSeal every few minutes.

These names were read in DocuSeal 2.3.5 on 2026-12-24. The fixed version of the box is newer (not confirmed there).

#### 8.5 The values

| Value | Secret? | Where | Example |
|---|---|---|---|
| Address of the API | No | Known | `http://signing:3000/api` on this box, `http://192.168.1.60:3000/api` on another computer, `https://api.docuseal.com` for the paid service |
| API key | Yes | DocuSeal, **Settings**, **API** | |
| Paid key | No | Your plan | `yes` or empty |
| Number of the signature sheet | No | The list in the guide | |

#### 8.6 In Statecraft

1. Open https://demo.worldofstatecraft.org/connections/services/docuseal/setup and follow the steps. Paste the key. Press **Check**.
2. Open https://demo.worldofstatecraft.org/node/signing and press **Test**. The connection then serves everybody on the box.
3. On the same page, press **Set the places to sign**. The app sets the places for ten people on the sheet. The app never changes another template.

A person who has a key of their own connects it in the same way. Their documents then use their own key.

An organization can have its own DocuSeal too. An officer opens the page of the organization, **Accounts**, **DocuSeal (signatures)**, and pastes the key there. The use **Send documents for signature** must stay on. The contracts and documents of the organization then use that DocuSeal.

#### 8.7 Send, sign and download

1. Open the agreement, or open the organization and its contract or document. Under **Signatures by phone**, press **Send for signature**. Only a party sees this part, and only when a signing program is connected.
2. For a document of an organization, pick the members who sign it. A person with no account is a guest: give the name, and a mail address when DocuSeal must send the link. Without an address, give the guest the link or the code that the page shows. The link opens a page of this box for that guest only: the document to read, the button to sign, and the signed copy when everybody has signed. It works from outside only when this box has an outside address.
3. Each signer gets a notification. It opens https://demo.worldofstatecraft.org/signatures . The signer reads the document, presses **Sign in DocuSeal**, signs, and comes back.
4. Press **Confirm my signature**. The signature counts in the app then, and not before.
5. When everybody has signed, each party downloads the signed PDF and the audit trail on the same page. **Numbers that prove the files** shows the SHA-256 of each file.

When the text changes after it was sent, the request ends. Send the new text again.

The guide **Sign or send a document** goes through these steps, for real or for practice. The assistant takes "Which documents wait for my signature", "Send the agreement for signature" and "Confirm my signature". It shows a card before each act, and it never signs for a person.

#### 8.8 Common errors

| Message | Fix |
|---|---|
| The address answers, but not as this service | Put `/api` at the end of the address. Only the paid service has no `/api`. |
| The service answered with 401 | Copy the key again. It is not your password. |
| The signing program is off | Press **Turn on**. When nothing happens for two minutes, the host step of the box does not run. |
| This page is for the owner of this box | A signer opened a part of the link. The whole link is needed. |

#### 8.9 What was proved with the free edition

This was run on 2026-12-24 with DocuSeal 2.3.5 in a closed test network, behind `docker/nginx/signing.conf`. Version 3.4.4 was not run there. Its list of addresses was read.

- The free edition takes a request for signature with the API key: `POST /api/submissions` with `template_id`, `send_email` and `submitters`. A `values` entry fills a field of the sheet by its name.
- Two signers opened `/s/...` at the name of the program without a pass, and signed. Every file of the page came. The credit of DocuSeal was in the page.
- The start page, the sign-in, the settings, the API and the setup answered 403 without the pass of the owner.
- DocuSeal posted `form.completed` for each signer and `submission.completed` at the end. The secret came as the header with the name that was set in DocuSeal.
- `GET /api/submissions/{id}/documents` gives the signed PDF. `audit_log_url` of `GET /api/submissions/{id}` gives the audit trail. Both links carry the **App URL** of DocuSeal. Inside the box, read the same path at `http://signing:3000`.
- With the program stopped, every address of the name shows the page "off" (503).

On 2026-12-25 the classes of the app ran against the same version, in a closed test network:

- The app set 43 places on the uploaded signature sheet and sent it to two signers. Names in Latin, Arabic and Japanese letters came out right on the signed page.
- Both signed over the public pages of DocuSeal. The app then read the state and took the signed PDF and the audit trail at the address of the API.
- The app ended a second request, and DocuSeal marked it as archived.
- One person can hold a paid key and a free one. The paid key signs the own documents of that person. **Test** puts the free one to work for everybody on the box. With a paid key only, that key serves everybody.
- The paid way (`POST /submissions/pdf`) was not run against the paid service.

---

## Group E: Accounts, phone, mail and model keys

Section numbers in this group count inside this group.

Checked on 2026-12-23. Each label of Statecraft was read in the page code and the English word list. Each provider link was opened, or it stands on a provider help page that was opened. "(not confirmed)" means that the provider page could not be read to check that name or link. The provider consoles need a sign-in, so their pages were not opened. Their addresses come from the provider's own help pages.

**Two words used here**

- A **secret** is a password or key. Paste it yourself. The assistant never reads it.
- The **return address** is the address on this box where the provider sends you back after you sign in.

The pages of Statecraft are described one time, in ["Where things are in Statecraft"](#where-things-are) near the top of this document.

---

<a id="svc-google"></a>

### 1. Google account (`google`)

#### 1. What it gives you

Your Google calendar, contacts and Gmail inbox on this box, read only. The box copies them every half hour. Work row: W-0606 (several accounts of one service).

#### 2. What you need

- A Google account.
- A project in the Google Cloud console. A project is free.
- A computer is easier than a phone for the Google part.

#### 3. At Google

Google's own guides for these parts: https://developers.google.com/workspace/guides/enable-apis , https://developers.google.com/workspace/guides/configure-oauth-consent , https://developers.google.com/workspace/guides/create-credentials

**A. Turn on three interfaces**

1. Open each link. Pick or make your project when Google asks. Then press **Enable**.
   - Calendar: https://console.cloud.google.com/apis/enableflow;apiid=calendar-json.googleapis.com
   - Contacts (People API): https://console.cloud.google.com/apis/enableflow;apiid=people.googleapis.com
   - Gmail: https://console.cloud.google.com/apis/enableflow;apiid=gmail.googleapis.com
2. Use the same project for all three, and for every step below. The name of the project is at the top of each console page.

**B. Name the app**

1. Open https://console.developers.google.com/auth/branding (menu: **Google Auth platform** > **Branding**).
2. If you see "Google Auth platform not configured yet", press **Get Started**.
3. Fill in **App name** and **User support email**. Press **Next**.
4. Under **Audience**, choose **External** for a normal Gmail account. Press **Next**.
5. Fill in **Email address**. Press **Next**.
6. Read the policy. If you agree, tick the box. Press **Continue**, then **Create**.

**C. Add yourself as a test user**

1. Open https://console.developers.google.com/auth/audience (menu: **Google Auth platform** > **Audience**).
2. Under **Test users**, press **Add users**.
3. Type the Gmail address you will connect. Add the address of a second account too, if you have one. Press **Save**.

**D. Add the permissions**

1. Open https://console.developers.google.com/auth/scopes (menu: **Google Auth platform** > **Data Access**).
2. Press **Add or Remove Scopes**.
3. Add these five: `openid`, `email`, `https://www.googleapis.com/auth/calendar.readonly`, `https://www.googleapis.com/auth/contacts.readonly`, `https://www.googleapis.com/auth/gmail.readonly`. The setup page in Statecraft shows them under **Permissions (scopes)** with a **Copy** button (part 5, step 4).
4. Press **Save**.

**E. Make the client**

1. Open https://console.developers.google.com/auth/clients (menu: **Google Auth platform** > **Clients**).
2. Press **Create Client**.
3. At **Application type**, choose **Web application**.
4. At **Name**, type a name you will know, for example Statecraft.
5. Under **Authorized redirect URIs**, press **Add URI**. Paste the return address from part 6.
6. Press **Create**.
7. **Copy the client secret now.** Google shows the full secret only one time, when the client is made. After that it shows only the last four characters. Google states this here: https://support.google.com/cloud/answer/15549257

#### 4. The values to carry

| Value | Secret? | Where at Google |
|---|---|---|
| Client ID | No | The window after **Create**. Later: the Clients page (link in E.1), open your client. |
| Client secret | **Yes.** Paste it yourself. The assistant never reads it. | Only the window after **Create**. If you lost it: open the client on the Clients page and press **Add Secret**. |

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/google/setup
2. **Who will own it**: tap your name, then **I did this, next**.
3. **Before you start**: tap **I did this, next**.
4. **Make an OAuth client at Google**: this step shows two boxes, **Return address (redirect address)** and **Permissions (scopes)**. Each has **Copy**. When part 3 is done, tap **I did this, next**.
5. **Enter the values**, from top to bottom:
   - **Client ID**: paste the Client ID.
   - **Client secret of your OAuth client**: paste the secret.
   - Tap **Save**.
6. **Sign in**: tap **Sign in to Google account**. Google opens in the same tab. Choose the account and allow every permission. You come back to this setup page.
7. **Check the connection**: tap **Check**.
8. **Copy your calendar and contacts**: tap **Copy now**.

**(b) For an organization**

At this time an organization's Google account can only be signed in and tested. No page copies its calendar, contacts or mail. To see the mail and calendar of an organization's Google account, connect it as your own with path (a).

1. Open the form **Connect an account for the organization** (see "Where things are in Statecraft", part 3).
2. **Service**: choose **Google account**. The page then shows the return address after the words "At the provider, register this return address:".
3. **Name of the account**: type a name, for example Office.
4. **Client ID**: paste it.
5. **Client secret of your OAuth client**: paste it.
6. **What the account may be used for**: four boxes are ticked. **Read the account** must stay ticked. The test uses it.
7. Tap **Add and sign in**. Sign in at Google.
8. You come back to the first section of the organization, not to the accounts. Tap **Accounts and payments** again. The account is in the list of the card **Outside accounts of the organization**.

#### 6. Return address

`https://demo.worldofstatecraft.org/connections/services/google/oauth/callback`

It is the same for you and for an organization. Paste it exactly, with no space and no `/` at the end.

#### 7. Check that it works

- For you: step **Check the connection**, button **Check**. Success: "**It works.** It works. The service answered." and "What the service said: The account answered."
- For an organization: in the list of accounts, at the account, tap **Test the account**. Success: "(name of the account) answered." It shows at the top of the card.
- Then **Copy now** answers with the number of events and contacts copied.

#### 8. Common errors

- **The redirect address does not match** (from Google): copy the return address again. Google says a change can take from 5 minutes to a few hours.
- **The app is not verified** (from Google): this is your own app. Choose the advanced link and go on.
- **The sign-in ends after seven days**: Google does this while the app is in testing (https://support.google.com/cloud/answer/15549945). The fix is the button **Publish app**. Its place is the Audience page, https://console.developers.google.com/auth/audience (place not confirmed). Google can still show the "not verified" page.
- **"The provider refused the request."**: the client secret is wrong. Make a new one with **Add Secret**, paste it, tap **Save**, sign in again.
- **"The sign-in at the provider did not match this request. Start again."** (organization): more than 10 minutes passed, or you used another browser. Tap **Sign in to the account** at the account again.
- **"The provider did not answer or refused the request."** at **Copy now**: one of the three interfaces in part 3A can be off.

---

<a id="svc-microsoft"></a>

### 2. Microsoft account (`microsoft`)

#### 1. What it gives you

The calendar, contacts and inbox of an Outlook.com or Microsoft 365 account, read only. The box copies them every half hour. Work row: W-0606.

#### 2. What you need

- The Microsoft account you want to connect.
- To register the app, Microsoft asks for "an Azure account that has an active subscription" and at least the role **Application Developer**: https://learn.microsoft.com/en-us/entra/identity-platform/quickstart-register-app . That page links to a free account.
- For a work account: your administrator gives the role.

#### 3. At Microsoft

**A. Register the app**

1. Open https://entra.microsoft.com and sign in.
2. Go to **Entra ID** > **App registrations**. Press **New registration**.
3. **Name**: type a name you will know, for example Statecraft.
4. **Supported account types**: open the list and choose **Any Entra ID Tenant + Personal Microsoft accounts**. With this choice you leave **Tenant** empty in Statecraft.
5. Press **Register**. The **Overview** page opens. It shows the **Application (client) ID**.

**B. Add the return address**

Microsoft's guide: https://learn.microsoft.com/en-us/entra/identity-platform/how-to-add-redirect-uri

1. In your app, under **Manage**, open **Authentication**.
2. On the tab **Redirect URI configuration**, press **Add Redirect URI**.
3. Choose the tile **Web**.
4. At **Redirect URI**, paste the return address from part 6. Press **Configure**.

**C. Add the permissions**

Microsoft's guide: https://learn.microsoft.com/en-us/entra/identity-platform/quickstart-configure-app-access-web-apis

1. From the **Overview** page of the app, open **API permissions**. Press **Add a permission** > **Microsoft Graph** > **Delegated permissions**.
2. Under **Select permissions**, tick `offline_access`, `User.Read`, `Calendars.Read`, `Contacts.Read` and `Mail.Read`. Use the search box to find each one.
3. Press **Add permissions**.
4. For a work account, an administrator can press **Grant admin consent for (your tenant)**.

**D. Make the secret**

Microsoft's guide: https://learn.microsoft.com/en-us/entra/identity-platform/how-to-add-credentials (tab "Add a client secret")

1. Open **Certificates & secrets** > **Client secrets**. Press **New client secret**.
2. Type a description. Choose when it ends. The longest time is 24 months. Write the date in your calendar.
3. Press **Add**.
4. Copy the text in the column **Value** now. Microsoft never shows it again after you leave the page. Do not copy the ID of the secret.

#### 4. The values to carry

| Value | Secret? | Where at Microsoft |
|---|---|---|
| Application (client) ID | No | **Overview** page of the app |
| Directory (tenant) ID | No | **Overview** page (not confirmed on Microsoft's page in this check). You need it only when you chose **Single tenant only**. |
| Client secret | **Yes.** Paste it yourself. The assistant never reads it. | **Certificates & secrets** > **Client secrets**, column **Value**, one time |

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/microsoft/setup
2. **Who will own it**: tap your name, then **I did this, next**.
3. **Before you start**: tap **I did this, next**.
4. **Register an app at Microsoft**: the box **Return address (redirect address)** is here, with **Copy**. The box **Permissions (scopes)** is below it. When part 3 is done, tap **I did this, next**.
5. **Enter the values**, from top to bottom:
   - **Application (client) ID**: paste it.
   - **Tenant (leave empty for any Microsoft account)**: leave it empty. Paste the Directory (tenant) ID only for a single tenant app.
   - **Client secret of your app registration (leave empty for a public client)**: paste the **Value**. Do not leave it empty: the app you made in part 3 needs it.
   - Tap **Save**.
6. **Sign in**: tap **Sign in to Microsoft account**. Choose the account and accept. You come back to this setup page.
7. **Check the connection**: tap **Check**.
8. **Copy your calendar and contacts**: tap **Copy now**.

**(b) For an organization**

As with Google, an organization's account can only be signed in and tested now. Nothing copies its mail or calendar. To see them, connect the account as your own with path (a).

1. Open the form **Connect an account for the organization** (see the top of this document).
2. **Service**: choose **Microsoft account**. The return address shows below.
3. Fill in, from top to bottom: **Name of the account**, **Application (client) ID**, **Tenant (leave empty for any Microsoft account)**, **Client secret of your app registration (leave empty for a public client)**.
4. Under **What the account may be used for**, leave **Read the account** ticked. Tap **Add and sign in**.
5. After the sign-in you are on the first section of the organization. Tap **Accounts and payments** again.

#### 6. Return address

`https://demo.worldofstatecraft.org/connections/services/microsoft/oauth/callback`

The same address for you and for an organization.

#### 7. Check that it works

- For you: **Check** answers "**It works.**" and "What the service said: The account answered."
- For an organization: **Test the account** answers "(name of the account) answered."

#### 8. Common errors

- **Microsoft asks for an administrator**: the administrator of the work account must allow the app (part 3C, step 4).
- **"The provider refused the request."** after the sign-in: you can have the ID of the secret and not its **Value**. Make a new secret, paste the **Value**, tap **Save**, sign in again.
- **The sign-in stopped after some months**: the client secret ended. Make a new one and save it.
- **"No account is signed in, or the provider ended the sign-in."**: go to the card **The connection** at the top and tap **Sign in again**.

---

<a id="svc-microsoft_app"></a>

### 3. Microsoft app without a person (`microsoft_app`)

#### 1. What it gives you

The box calls Microsoft 365 as the app itself. No person signs in. It can read the name of the organization and the first 25 users. **You do not need this for your mail or calendar.** Use section 2 for that.

#### 2. What you need

- A Microsoft 365 work directory. Microsoft does not offer these two calls for a personal account.
- An administrator who can grant permissions.

#### 3. At Microsoft

1. Open https://entra.microsoft.com . Go to **Entra ID** > **App registrations** > **New registration**.
2. Type a **Name**. At **Supported account types**, choose **Single tenant only**. Press **Register**.
3. Open **API permissions** > **Add a permission** > **Microsoft Graph** > **Application permissions**.
4. Tick `Organization.Read.All` (the check uses it) and `User.Read.All` (the list of users needs it). Press **Add permissions**.
5. Press **Grant admin consent for (your tenant)** and confirm.
6. Open **Certificates & secrets** > **Client secrets** > **New client secret**. Press **Add**. Copy the **Value** now.

Microsoft's guide for the permissions: https://learn.microsoft.com/en-us/entra/identity-platform/quickstart-configure-app-access-web-apis

#### 4. The values to carry

| Value | Secret? | Where at Microsoft |
|---|---|---|
| Directory (tenant) ID | No | **Overview** page (not confirmed on Microsoft's page in this check) |
| Application (client) ID | No | **Overview** page |
| Client secret | **Yes.** Paste it yourself. The assistant never reads it. | **Client secrets**, column **Value**, one time |

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/microsoft_app/setup
2. Tap your name, then **I did this, next** until the step **Enter the values**.
3. Fill in, from top to bottom:
   - **Tenant ID**
   - **Application (client) ID**
   - **Scope (leave empty for Microsoft Graph)**: leave it empty.
   - **Client secret of the app registration**
4. Tap **Save**. The step **Check the connection** opens. Tap **Check**.

**To run its two actions.** The setup page has no button for them and no link to them. They are on another page:

1. Open https://demo.worldofstatecraft.org/connections/services?open=microsoft_app
2. The card **Microsoft app** is open at the top. Go down its numbered steps to the last one, **Check that it works**.
3. Under the button **Test connection** is a line named **Try it**. Tap it. It opens two buttons: **The organization** and **First 25 users**. Tap one.
4. The result stands below the two buttons: the name of the action with **The service did it** or **The service said no**. Tap **Show what the service answered** to read the full answer.

**(b) For an organization**

Not offered. This service is not in the organization's list. Connect it as your own.

#### 6. Return address

None. No person signs in.

#### 7. Check that it works

**Check** answers "**It works.**" and "What the service said: Connected."

#### 8. Common errors

- **"The service answered, but it refused the key or the password."**: the administrator did not grant `Organization.Read.All`. Do part 3, steps 4 and 5.
- **"The address is not allowed or is not written right."** with "What the service said: The service refused the credential, or the address is not allowed.": Microsoft gave no access. Check the Tenant ID, the client ID and the secret **Value**.

---

<a id="svc-second-account"></a>

### 4. A second account of the same service (guide `second-account`)

#### 1. What it gives you

Your home account and your work account side by side, for Google or Microsoft. Work row: W-0606.

#### 2. What you need

- The first account is connected (section 1 or 2).
- The sign-in of the other account.

#### 3. At the provider

You do not make a second app. The second account uses the same app.

- **Google**: add the second address as a test user at https://console.developers.google.com/auth/audience , under **Test users**, button **Add users**.
- **Microsoft**: the app must allow the other account (section 2, part 3A, step 4).

#### 4. The values to carry

None.

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services?open=google (for Microsoft: https://demo.worldofstatecraft.org/connections/services?open=microsoft ).
2. The card **Google account** is open at the top. Go below its numbered steps to the heading **Your accounts of Google account**.
3. Below the list of accounts is the box **Add another account. Give it a name.** Type a name, for example Work.
4. Tap **Add account**. The card of the new account opens at the top. Its title is "Google account · Work".
5. Go to its step **Sign in to Google account**. Tap the button **Sign in to Google account**.
6. **Choose the other account** at the provider.

The guide says the same steps aloud: https://demo.worldofstatecraft.org/flows/second-account . Its last button is **Test both now**.

**(b) For an organization**

Fill in the form **Connect an account for the organization** again, with a different **Name of the account**. You must type the client ID and the secret again.

#### 6. Return address

The same address as for the first account. Add nothing at the provider.

#### 7. Check that it works

- In the guide, **Test both now** answers "All 2 accounts answered."
- On the card: step **Check that it works**, button **Test connection**. It answers "Google account: The account answered." at the top of the card.

#### 8. Common errors

- **"(account) is stored on this box already, under the name (name). Sign in again and pick a different account at the provider."**: you chose the same account again. Sign in again and pick the other one.
- **"You already have an account with that name. Use a different name."**: type another name.

---

<a id="svc-texts"></a>

### 5. Texts and calls with Twilio (`texts`, page `/outside`)

#### 1. What it gives you

The box reads and sends texts on your Twilio number. It also takes calls, with your own call rules and voicemail. Work row: W-0622.

#### 2. What you need

- A paid Twilio account. A trial account cannot send your own words. It sends only Twilio's templates, to at most 5 checked numbers, and ends after 30 days: https://www.twilio.com/docs/usage/tutorials/how-to-use-your-free-trial-account
- One Twilio number that can send texts and take calls. Twilio charges for the number, the texts and the calls. Some countries ask for documents or a registration first.

#### 3. At Twilio

Twilio has two forms of its Console. The new one is at https://1console.twilio.com/ . The old one ("Legacy Console") is at https://console.twilio.com/ .

1. Sign in.
2. If you have no number, buy one:
   - New Console: **Communications** > **Phone numbers & senders**, tab **Phone Numbers**, button **Buy a phone number**. Guide: https://www.twilio.com/docs/numbers-and-senders/add-numbers-and-senders
   - Old Console: tab **Develop**, then **Phone Numbers** > **Manage** > **Buy a number**. Press **Search**, then **Buy** at a number. Guide: https://www.twilio.com/docs/phone-numbers/legacy-console/buy-a-phone-number
3. Find the **Account SID** and the **Auth Token**:
   - New Console: they stand on the home page, https://1console.twilio.com/
   - Old Console: page **API Keys & Tokens**, https://console.twilio.com/us1/account/keys-credentials/api-keys
4. The Auth Token is hidden. Press the control that shows it (name not confirmed). Copy it.

You do not enter an address at Twilio by hand. A button in Statecraft does it (part 5, step 9).

#### 4. The values to carry

| Value | Secret? | Where at Twilio |
|---|---|---|
| Account SID (starts with AC) | No | The page in part 3, step 3 |
| Your number, for example +15555550100 | No | The list of your numbers (old Console: **Phone Numbers** > **Manage** > **Active numbers**) |
| Auth Token | **Yes.** Paste it yourself. The assistant never reads it. | The page in part 3, step 3 |

#### 5. In Statecraft

**(a) For you**

First, save the account:

1. Open https://demo.worldofstatecraft.org/connections/services/texts/setup
2. Tap your name, then **I did this, next** until the step **Enter the values**.
3. Fill in, from top to bottom:
   - **Account SID**
   - **Your number (+15555550100)**: write the plus and the country code, with no spaces.
   - **Twilio auth token**
4. Tap **Save**. The step **Check the connection** opens. You can leave it. See part 7 for why.

Then, send the texts and calls to this box:

5. Open https://demo.worldofstatecraft.org/outside . The page title is **People outside the mesh**.
6. Go down to the card **Phone numbers**. Your number stands under **Your numbers**, with the mark **Ready**.
7. Under the number are two buttons. Tap the first, **Check this number at Twilio**. It reads the number and changes nothing.
8. Read the answer below the two buttons.
9. Tap the second, **Send its calls and texts to this box**.

**What that button changes at Twilio.** It writes three addresses of this box into the settings of the number: the one for incoming texts, the one for incoming calls, and the one for call reports. **The addresses that stood there are replaced.** If another program uses this number, write its addresses down first.

10. In the line of the number, tap **Change**. The form **Change this number** is lower in the same card, below the list of numbers.
11. Under **Devices to ring**, tap **Add a device**. At **Device 1**, type your own phone with plus and country code. Tap **Save** at the end of the form. With no device, calls go to voicemail.
12. In the line of the number, tap **Call rules** when you want other rules for days and hours. Tap **Save the rules** at the end.

**(b) For an organization**

The organization's form does not offer Twilio. Use this way:

1. Open https://demo.worldofstatecraft.org/connections#add-secret . The page title is **Keys and vault**. The form has the heading **Save secret**. It is at the end of the card **Stored credentials**.
2. Fill in **Name**. At **Kind of credential**, choose **Twilio**.
3. Fill in **Account SID** and **Auth token**.
4. At **Owner**, choose the organization. This box shows only when you manage an organization. Tap **Save secret**.
5. Open https://demo.worldofstatecraft.org/outside . In the card **Phone numbers**, go to the heading **Add a Twilio number**.
6. Fill in **Your Twilio number, with a plus and the country code**. At **Twilio credential**, choose the one you stored. The list shows the name and the owner. It also lists credentials that are not of Twilio: choose with care. Leave **Account SID** empty.
7. Tap **Add**. Then do steps 7 to 12 above.

The organization owns the key. The number, its texts and its calls stand on your own page.

#### 6. Return address

None for a sign-in. The three addresses for the number stand at your number under the line **Enter the addresses at Twilio yourself** (tap it to open): **A message comes in**, **A call comes in**, **Call status changes**. Use them only when the button does not work.

#### 7. Check that it works

- Use **Check this number at Twilio** on https://demo.worldofstatecraft.org/outside , card **Phone numbers**. Success is: "Twilio answered. Your account holds this number, and its texts and calls come to this box."
- Before you tap the second button, this answer is normal: "Twilio answered and your account holds this number. Twilio does not send its texts and calls to this box yet."
- Do not trust **Check** on the setup page for this service. The code asks Twilio at an address that Twilio does not document. It can answer "It does not work yet. The service answered, but it does not know that path." when your values are right (not tested with a live account).
- Last test: send a text from another phone to the number. It shows on https://demo.worldofstatecraft.org/outside in the card **Threads**.

#### 8. Common errors

- **"Twilio did not accept the Account SID and the auth token."**: copy both again.
- **"This Twilio account does not hold the number (number)."**: check the number, or you copied the SID of another Twilio account.
- **"Enter your Twilio number in full, with a plus and the country code. For example +15555550100."**: write it that way.
- **"Twilio cannot reach this box yet. The box needs an outside address first."**: tap the link **Reach this box from outside** beside it. The second button stays off until this is done.
- **"Add a device to ring on the Phone numbers page first."**: do part 5, steps 10 and 11.
- **"Your Twilio number cannot ring itself."**: type your own phone at **Device 1**, not the Twilio number.
- **"Twilio refused the text. Its answer number is (number)."**: search that number at https://www.twilio.com/docs/api/errors (link not opened in this check).

---

<a id="svc-phone"></a>

### 6. Phone through your own softphone service (`phone`)

#### 1. What it gives you

The page https://demo.worldofstatecraft.org/workspace/phone dials and hangs up through a phone program that you run yourself.

**Most people do not need this.** Section 5 gives you calls with Twilio and needs no program.

#### 2. What you need

- A softphone service that you run on a machine that stays on. **Statecraft does not supply this program, and no page says where to get it.** Without it, stop here and use section 5.
- A SIP domain, for example at Twilio.

#### 3. At the provider (Twilio, for the SIP domain)

Twilio's guide: https://www.twilio.com/docs/voice/api/sending-sip

1. New Console: open https://1console.twilio.com/ . Go to **Voice** > **SIP Domains**. Press **Create SIP Domain**.
2. Old Console: **Programmable Voice** > **SIP Domains/Endpoints**, https://www.twilio.com/console/voice/sip/endpoints . Press the **+** button.
3. Fill in **Friendly Name** and the domain name. The full name ends with `.sip.twilio.com`.
4. Choose a credential list or an IP access control list. Twilio asks for at least one of the two.

#### 4. The values to carry

| Value | Secret? | Where |
|---|---|---|
| Address of the softphone service, with the port | No | Your own machine |
| SIP domain, for example yourname.sip.twilio.com | No | The SIP domain page at Twilio |
| Service token | **Yes.** Paste it yourself. The assistant never reads it. | You chose it when you started the program |

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/phone/setup
2. Tap your name, then **I did this, next** until the step **Enter the values**.
3. Fill in, from top to bottom: **Address of the softphone service**, **SIP domain calls go out through (for example yourname.sip.twilio.com)**, **Service token**.
4. Tap **Save**, then **Check**.

**(b) For an organization**

Not offered. Use section 5, path (b).

#### 6. Return address

None.

#### 7. Check that it works

**Check** answers "**It works.**" and "What the service said: Connected."

#### 8. Common errors

- **"The service did not answer."**: the program is off, or this box cannot reach its address.
- **"The service answered, but it refused the key or the password."**: the token is not the one the program has.

---

<a id="svc-mail"></a>

### 7. Mail

There are three different things. Most people need only A.

- **A. Your mailbox**: read and send with an address you have already.
- **B. A check of a stored mailbox credential**: only when you store the password first.
- **C. The mail server of this box**: only when this box itself receives mail for your own domain.

#### 1. What it gives you

- A: the newest mail of any mail provider is copied every 30 minutes. Mail you approve goes out through the same mailbox.
- C: addresses on your own domain. Work rows: W-0501, W-0683.

#### 2. What you need

- A: the mail address, a password that works for mail programs, the IMAP server name, and the SMTP server name for sending.
- **Gmail** needs an app password. The Google account must have 2-Step Verification on.
- **Outlook.com**: Microsoft says "Outlook.com requires the use of Modern Auth / OAuth2" for IMAP and SMTP: https://support.microsoft.com/en-us/office/pop-imap-and-smtp-settings-for-outlook-com-d088b986-291d-42b8-9564-9c414e2aa040 . The mailbox form here signs in with a password only. Use section 2 to read an Outlook.com account. Sending from Outlook.com through this form was not tested.
- C: you are the operator of the box, and you own a domain.

#### 3. At the provider

**Gmail**

1. Open https://myaccount.google.com/apppasswords and sign in. Google's help page: https://support.google.com/accounts/answer/185833
2. Make a new app password. Give it the name Statecraft (the steps on that page are not confirmed).
3. Copy the 16 characters. If the page does not offer an app password, the account is a work or school account, uses only security keys, or has Advanced Protection.
4. IMAP is always on in Gmail. You do not switch it on.
5. Server names, from Google: `imap.gmail.com` for reading (port 993) and `smtp.gmail.com` for sending (port 465). Source: https://developers.google.com/workspace/gmail/imap/imap-smtp

**Another provider**

Open its help pages. Search for "IMAP". Copy the IMAP server, the SMTP server and the user name. Look for "app password".

#### 4. The values to carry

| Value | Secret? | Where |
|---|---|---|
| Mail address | No | Your mail account |
| Password or app password | **Yes.** Paste it yourself. The assistant never reads it. | The app password page of your provider |
| IMAP server, SMTP server | No | The help pages of your provider |

#### 5. In Statecraft

**(a) For you: connect a mailbox (A)**

1. Open https://demo.worldofstatecraft.org/workspace/inbox#mbx-h . The page is **Inbox**. The card is **Your mailboxes**.
2. Go to the heading **Connect a mailbox** in that card, below the list of mailboxes. Fill in, from top to bottom:
   - **How do you sign in?**: leave **With an address and a password**.
   - **Mail address**
   - **Password**: paste the app password.
   - **Server for reading (IMAP)**
   - **Server for sending (SMTP)**: leave it empty when you only read.
3. Tap **More settings** only for another user name or port. It opens **Name in your lists**, **User name**, **Port for reading** and **Port for sending**. An empty port means the usual one: 993 for reading, 465 for sending.
4. Tap **Connect**.

**(a) For you: store the credential first (B)**

1. Open https://demo.worldofstatecraft.org/connections/setup/mail_imap (for sending: https://demo.worldofstatecraft.org/connections/setup/mail_smtp ). You can also say "connect my mailbox".
2. The guide shows the steps at your mail provider. Then it asks for **IMAP server** (or **SMTP server**), **Port**, **User name** and **App password**. Press **Save and go on**. The password goes into your vault. A mailbox you stored before is in the fold **Or use a mailbox you stored before**.
3. At **Test the connection**, press **Test now**.
4. For sending, do it again with the second address.
5. Go back to **Your mailboxes** (step 1 of A). At **How do you sign in?**, choose **With a stored credential**. Fill in **Mail address**. Choose **Credential for reading** and **Credential for sending**. Tap **Connect**.

**(b) For an organization**

The organization page has no mailbox form. Open https://demo.worldofstatecraft.org/connections#add-secret . Choose the kind **Mailbox, reading (IMAP)**. Before you tap **Save secret**, choose the organization at **Owner**. That box shows only when you manage an organization. The organization then owns the password. The mailbox itself stands on your own **Inbox** page.

**The mail server of this box (C)**

1. Open https://demo.worldofstatecraft.org/settings/mail . The title is **Mail on this box**.
2. Card **Your address** shows your address on this box. If you have none, tap **Addresses and domains**.
3. Card **Records for (your domain)** shows each DNS record. At the end of the card, tap **Make the signing key** first. Then tap **Copy** at each record and add it where your domain's records are kept.
4. Tap **Check** at the end of that card. Each record then shows **Found** or **Not found**. A new record can take some hours.
5. Card **The mail server of this box** (operator only): tick **Take and send mail on the domains of this box**.
6. At **Send outgoing mail through**, choose a stored SMTP credential when your internet line blocks mail. Tap **Save**.
7. Under the heading **The mail program** in the same card, tap **Start**. Read the list **What you do once, outside this page**: it names port 25 and the reverse name.

#### 6. Return address

None.

#### 7. Check that it works

- A: "The mailbox is connected. The first copy has started." The mailbox then shows **Working** in the list.
- B: "**It works.**" and "What the service said: The mail server accepted the user name and the password."
- C: each record shows **Found**, and the card shows "The mail server is on."

#### 8. Common errors

- **"The mail server refused the user name or the password."**: use an app password, not your main password.
- **"The mail server did not answer on port (port)."**: check the server name and the port.
- **"The server offers no protected connection on port (port). The password was not sent."**: leave the port empty.
- **"That mailbox is connected already."**: it stands in the list **Your mailboxes**.
- **All Google app passwords stopped**: Google ends them when you change the password of the Google account. Make a new one.

---

<a id="svc-model"></a>

### 8. Assistant model with a key (`model`)

#### 1. What it gives you

The language model that answers open questions for you. Work row: W-0631 (context size).

#### 2. What you need

- An account at a model provider, with a way to pay. This section uses Claude. OpenAI works the same way.

#### 3. At the provider

**Claude**

The guide of the provider: https://platform.claude.com/docs/en/get-api-key

1. Open https://platform.claude.com/ and sign in.
2. Add a way to pay in the Console (page not confirmed).
3. Open https://platform.claude.com/keys/api-keys
4. Press **Create key**. If the window first offers other ways to connect, press **Somewhere else**.
5. Type a name, for example Statecraft.
6. **Expires**: choose how long the key lasts. You cannot change it later.
7. **Linked account**: choose your name with **(you)**.
8. **Scope**: choose one workspace. Do not choose **Organization**. A key for the organization needs one more value with each request, and this box has no field for it.
9. Make the key and copy it now. The Console shows the full key one time.

**OpenAI**

1. Open https://platform.openai.com/api-keys . OpenAI asks for a mobile number for the first key.
2. Create a new secret key (button name not confirmed). Copy it now.

#### 4. The values to carry

| Value | Secret? | Where |
|---|---|---|
| Endpoint | No | Claude: `https://api.anthropic.com/v1` . OpenAI: `https://api.openai.com/v1` |
| Model name, for example `claude-opus-5-6` | No | Claude: https://platform.claude.com/docs/en/models/overview . OpenAI: https://developers.openai.com/api/docs/models |
| API key | **Yes.** Paste it yourself. The assistant never reads it. | The API keys page, one time |

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/model/setup
2. Tap your name, then **I did this, next** until the step **Enter the values**.
3. Fill in, from top to bottom:
   - **Endpoint (for example https://api.anthropic.com/v1)**
   - **Model name**: write it exactly as the provider does.
   - **Can this model see pictures? Type yes or no**: for the Claude models, type yes.
   - **Context size of this model in tokens (for example 8192). Leave empty to use the size set for this box**: leave it empty when you are not sure.
   - **Model API key**: paste the key.
4. Tap **Save**, then **Check**.

**(b) For an organization**

Not offered on the organization page. The organization can own the key:

1. Open https://demo.worldofstatecraft.org/connections#add-secret . Fill in **Name**. At **Kind of credential**, choose **Model API key (OpenAI and compatible)**. Leave **Endpoint, when it is not the default** empty. Paste the key at **API key**. At **Owner**, choose the organization. Tap **Save secret**.
2. In path (a), step 3, below the box **Model API key**, tap the line **Or use a key you stored before** and choose that key. Leave **Model API key** empty.

#### 6. Return address

None.

#### 7. Check that it works

1. **Check** answers "**It works.**" and "What the service said: The endpoint answered."
2. This check asks only for the list of models. It does **not** test the model name or your credit.
3. So also ask the assistant one open question. An answer means that the model name is right.

#### 8. Common errors

- **"The service answered, but it refused the key or the password."**: the key is wrong or has ended. Make a new one.
- **"The check did not pass. The words of the service are below."** with a Claude key: the Claude documentation names two possible causes. A key with the scope **Organization** needs a workspace value that this box does not send: make a key for one workspace. A direct request also needs a version value (`anthropic-version`), and the check sends none. This was not tested with a live key. If the check fails and the key is for one workspace, ask the assistant one question. If it answers, the connection works.
- **"The service answered, but it does not know that path."**: the endpoint must end with `/v1`.
- **The check passes but the assistant does not answer**: check the model name and the credit at the provider.

---

<a id="svc-local_model"></a>

### 9. Local model with Ollama (`local_model`)

#### 1. What it gives you

A model on your own network. Your questions stay on your network. Work row: W-0631.

#### 2. What you need

- A computer that stays on, with Ollama (https://docs.ollama.com/) and one model.
- This box must reach that computer on the network.

#### 3. On the computer with Ollama

1. Download a model. Then type `ollama list` to see its exact name.
2. Ollama answers only its own computer at first (address 127.0.0.1, port 11434). Set `OLLAMA_HOST` to `0.0.0.0:11434` so that this box can reach it. On Windows:
   - Quit Ollama from its icon in the task bar.
   - Open Settings (Windows 11) or Control Panel (Windows 10) and search for **environment variables**.
   - Click **Edit environment variables for your account**.
   - Make a variable `OLLAMA_HOST` with the value `0.0.0.0:11434`. Click OK.
   - Start Ollama again from the Start menu.
3. The steps for Linux and Mac: https://docs.ollama.com/faq
4. Do this only on your home network. Ollama asks for no password, so anybody on that network can use it.

#### 4. The values to carry

No value is a secret.

- Endpoint: `http://the-address-of-that-computer:11434/v1`
- Model name: as `ollama list` shows it.

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/local_model/setup
2. Tap your name, then **I did this, next** until the step **Enter the values**.
3. Fill in, from top to bottom: **Endpoint (for example http://192.168.1.50:11434/v1)**, **Model name**, **Can this model see pictures? Type yes or no**, **Context size of this model in tokens (for example 8192). Leave empty to use the size set for this box**. The last two can be empty. This service has no key box.
4. Tap **Save**, then **Check**.
5. Say to the assistant: use the local model.

**(b) For an organization**

Not offered.

#### 6. Return address

None.

#### 7. Check that it works

**Check** answers "**It works.**" and "What the service said: The endpoint answered." It does not test the model name. Ask one question to test it.

#### 8. Common errors

- **"The service did not answer."**: `OLLAMA_HOST` is not set, a firewall stops port 11434, or you typed `localhost`. Use the network address of the computer.
- **"The service answered, but it does not know that path."**: the address must end with `/v1`.

---

<a id="svc-speech_to_text"></a>

### 10. Speech to text account (`speech_to_text`)

#### 1. What it gives you

An outside service that turns the audio of a public meeting into text. With no account, the box uses its own built-in speech to text. Work row: W-0967. **You can do without this.**

#### 2. What you need

- An account at a service with the OpenAI audio interface, with a way to pay. This section uses OpenAI.

#### 3. At OpenAI

1. Open https://platform.openai.com/api-keys
2. Create a new secret key (button name not confirmed). Copy it now.
3. Choose the model. The page in Statecraft gives `whisper-1` as the example. **OpenAI stops `whisper-1` and `gpt-4o-transcribe` on 26 February 2027**: https://developers.openai.com/api/docs/deprecations.md . OpenAI names `gpt-transcribe` as the replacement for files. It is not tested with this box.

#### 4. The values to carry

| Value | Secret? | Where |
|---|---|---|
| Endpoint: `https://api.openai.com/v1` | No | This line |
| Model name: `whisper-1` until 26 February 2027 | No | https://developers.openai.com/api/docs/guides/speech-to-text |
| API key | **Yes.** Paste it yourself. The assistant never reads it. | The API keys page, one time |

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/speech_to_text/setup
2. Tap your name, then **I did this, next** until the step **Enter the values**.
3. Fill in, from top to bottom: **Endpoint (for example https://api.openai.com/v1)**, **Model name (for example whisper-1)**, **Speech service API key**.
4. Tap **Save**, then **Check**.
5. To use it, switch it on. Open https://demo.worldofstatecraft.org/connections (page title **Keys and vault**). Go to the card **Transcription and translation services**. In its first group, tick **Use my speech to text account**.
6. Leave **Private rooms may use the outside account** off, unless you want private audio to leave the box.

**(b) For an organization**

Not offered on the organization page. In the card of step 5, each community of yours has a group with the box **Offer my speech to text account to this community**.

#### 6. Return address

None.

#### 7. Check that it works

**Check** answers "**It works.**" and "What the service said: The endpoint answered." It tests the address and the key, not the model name.

#### 8. Common errors

- **"The service answered, but it refused the key or the password."**: make a new key.
- **The check passes but no text comes**: the model name is wrong or has ended.

---

<a id="svc-translation"></a>

### 11. Translation account, DeepL (`translation`)

#### 1. What it gives you

Translates the captions and the transcript of a public meeting. With no account, the box uses its built-in translation. Work row: W-0967. **You can do without this.**

#### 2. What you need

- A DeepL API plan, free or paid. The normal DeepL translator plan may not include it (not confirmed).

#### 3. At DeepL

DeepL's guide: https://developers.deepl.com/docs/getting-started/auth

1. Open https://www.deepl.com/your-account/keys and sign in. This is the tab **API Keys** of your account.
2. Copy the key, or create one in the same tab (button name not confirmed).
3. Look at the end of the key. A free key ends with `:fx`.

#### 4. The values to carry

| Value | Secret? | Where |
|---|---|---|
| Address | No | Free key: `https://api-free.deepl.com` . Paid key: `https://api.deepl.com` |
| API key | **Yes.** Paste it yourself. The assistant never reads it. | Tab **API Keys** |

#### 5. In Statecraft

**(a) For you**

1. Open https://demo.worldofstatecraft.org/connections/services/translation/setup
2. Tap your name, then **I did this, next** until the step **Enter the values**.
3. Fill in **Address (https://api-free.deepl.com or https://api.deepl.com)** and **DeepL API key**.
4. Tap **Save**, then **Check**.
5. To use it, switch it on. Open https://demo.worldofstatecraft.org/connections . In the card **Transcription and translation services**, first group, tick **Use my translation account**.

**(b) For an organization**

Not offered on the organization page. Each community of yours has the box **Offer my translation account to this community** in the same card.

#### 6. Return address

None.

#### 7. Check that it works

**Check** answers "**It works.**" and "What the service said: Connected." It reads the usage count. It translates nothing.

#### 8. Common errors

- **"The service answered, but it refused the key or the password."**: the address and the key can be of different plans. A key with `:fx` needs `https://api-free.deepl.com`.
- **DeepL answers 456**: the quota of your plan is used up (https://developers.deepl.com/docs/best-practices/error-handling).

---

## Group F: Home and network

Section numbers in this group count inside this group.

Checked on 2026-12-23 against the code of the main checkout and the provider pages.

Words in **bold** are the words on the screen. A name with the mark (not confirmed) was not seen on an official provider page on that day. Providers change their menus. When a name differs, look for the closest name.

Nobody opened Demo in a browser for this group. All Statecraft labels come from the code and the English text files. Demo can run another version.

### Read this first: the steps that are the same for every service

**Sign in first.** Open https://demo.worldofstatecraft.org and sign in. Every link below needs it.

**Organizations.** The code offers none of the services in this group to an organization. The section Accounts of an organization lists only sign-in services and post or stream keys. For every service here, use the personal path or the box path below. "Organization path: none" means this.

**Return address.** No service in this group uses a sign-in at a provider. You enter no return address (redirect URI) anywhere. "Return address: none" means this.

**The box must reach the device.** An address such as 192.168.1.50 works only when the box is on the same home network as the device. This applies to Demo too. The code cannot show which network Demo is on.

The pages of Statecraft are described one time, in ["Where things are in Statecraft"](#where-things-are) near the top of this document.

---

<a id="svc-home_assistant"></a>

### Home Assistant

1. **What it gives you.** Lights, climate and the TV through your Home Assistant. The code names no work row at this connection.
2. **Before you start.** Home Assistant must run on your home network. You need a user in it. Install guide: https://www.home-assistant.io/installation/
3. **At Home Assistant.**
   1. Open your own Home Assistant in the browser. The address is often http://homeassistant.local:8123 (not confirmed). Your address is not a public link.
   2. Optional: add the TV first. Open **Settings**, then **Devices & services**. Press **Add Integration** at the bottom right. Search for your TV. LG guide: https://www.home-assistant.io/integrations/webostv/
   3. Open **User profile**. It is your user name at the bottom of the left menu (place not confirmed).
   4. Open **Security**. Official page: https://www.home-assistant.io/docs/authentication/
   5. Find **Long-lived access tokens** on that page. Press **Create token** (button name not confirmed).
   6. Type a name, for example Statecraft. Confirm. Copy the token. It shows one time.
4. **Values to carry.**
   - Address: not secret. It is in the address bar of your browser, with the port. Example: http://192.168.1.50:8123
   - Token: **secret**. It is in the window after you create it.
5. **In Statecraft.** Personal path:
   1. Open https://demo.worldofstatecraft.org/connections/services/home_assistant/setup
   2. Press the button with your name. Press **I did this, next** three times (owner, **Before you start**, **Add your TV and devices**) and one more time at **Make an access token**.
   3. On **Enter the values**, box 1 is **Address (for example http://192.168.1.50:8123)**. Paste the address with no path after the port. Use the number form.
   4. Box 2 is **Long-lived access token**. Paste it yourself; the assistant never reads it.
   5. Press **Save**. On **Check the connection** press **Check**. Then press **I did this, next**.
   6. On **Pick the TV** the page lists your players as buttons. Press the name of your TV. You do not type its ID. You can press **Skip this step**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** **Check** answers **It works.** Your devices then show at https://demo.worldofstatecraft.org/workspace/devices
8. **Errors.**
   - "The service answered with 401": make a new token.
   - "No TV or player yet. Add it in Home Assistant, then check again.": add the TV in Home Assistant. Then press **Check again** on **Pick the TV**.

---

<a id="svc-zabbix"></a>

### Zabbix

1. **What it gives you.** Problems on your machines become alerts and tasks. Work rows: W-0724, W-0739.
2. **Before you start.** A running Zabbix server. A Zabbix user that can only read, in a user group with read access to your host groups. A user of the type User sees no hosts until its group gets access: https://www.zabbix.com/documentation/current/en/manual/config/users_and_usergroups/permissions
3. **At Zabbix.** Official page: https://www.zabbix.com/documentation/current/en/manual/web_interface/frontend_sections/users/api_tokens
   1. Open your own Zabbix page and sign in as an administrator.
   2. In the left menu open **Users**, then **API tokens**.
   3. Press **Create API token** at the top right.
   4. In **Name** type Statecraft. At **User** press **Select** and choose the user that can only read.
   5. **Set expiration date and time**: clear it for no end date, or set **Expiry date**.
   6. Leave **Enabled** on. Press **Add**.
   7. Copy the **Auth token**. It shows one time. Press **Close**.
4. **Values to carry.**
   - Address: not secret. It is in the address bar of your browser. Example: http://192.168.1.70/zabbix. Leave out everything after /zabbix.
   - Auth token: **secret**. It is on the page after you press **Add**.
5. **In Statecraft.** Box path, owner of the box only:
   1. Open https://demo.worldofstatecraft.org/connections/services/zabbix/setup
   2. On **Who will own it** press **This box**. Press **I did this, next** until you see **Enter the values**.
   3. Box 1: **Address (for example http://192.168.1.70/zabbix)**.
   4. Box 2: **Zabbix API token**. Paste it yourself; the assistant never reads it.
   5. Press **Save**, then **Check**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.** Then open https://demo.worldofstatecraft.org/machines (page **Machines and network**). Find the card with Zabbix in its heading. Press **Read now**. Open problems show under **Problems**. The check also passes when the user sees no hosts. If the list stays empty, check the read access of the user group.
8. **Errors.** "Zabbix refused the token or the address.": open the address in a browser. If you see the Zabbix sign-in page, the address is right. Then make a new token.

---

<a id="svc-unifi"></a>

### UniFi

1. **What it gives you.** Which network devices are online, how they connect, and the state of the internet line. Read only. Work rows: W-0724, W-0739, W-0849.
2. **Before you start.** A UniFi gateway or a UniFi Network server on the network of the box. Use one of two ways. Way A is a local account that can only view. Way B is an API key.
3. **At UniFi.** Ubiquiti blocks the automatic read of its help pages. All UniFi names below come from search results and other guides (not confirmed). Official article on the API (a search lists it; its text was not read): https://help.ui.com/hc/en-us/articles/30076656117655

   Way A, local view-only account (all names not confirmed):
   1. Open the address of your controller in the browser, for example https://192.168.1.1 . Sign in as an administrator.
   2. Open **Settings**, then **Admins & Users**.
   3. Press **Create a New Admin**.
   4. Turn on **Restrict to Local Access Only**.
   5. Type a user name and a password that you use nowhere else.
   6. Turn off **Use a Predefined Role** if you see it. For Network choose **View Only**. Save.

   Way B, API key:
   1. Open UniFi Network. Open **Settings**, then **Control Plane**, then **Integrations** (from search results of the Ubiquiti help center).
   2. Press **Create API Key** or **Create New API Key** (the name changes with the version). Give it a name.
   3. Copy the key. It shows one time. A key from the cloud site unifi.ui.com is a different key. It does not fit here.
4. **Values to carry.**
   - Address of the controller: not secret. It is in the address bar.
   - Site name: not secret. Leave it empty for one site. Else it is the short name in the address bar of the controller.
   - Way A: account name, not secret. Password, **secret**.
   - Way B: API key, **secret**.
5. **In Statecraft.** Box path, owner of the box only:
   1. Open https://demo.worldofstatecraft.org/connections/services/unifi/setup
   2. On **Who will own it** press **This box**. Press **I did this, next** until you see **Enter the values**.
   3. Box 1: **Address of the controller (for example https://192.168.1.1, or https://192.168.1.5:8443 for a controller you host yourself)**.
   4. Box 2: **Site name (leave empty for default)**.
   5. Box 3: **Account name (only when your controller makes no API keys)**. Way A: type the account name. Way B: leave it empty. A filled box tells the app that the next box holds a password.
   6. Box 4: **UniFi API key (read only), or the password of the read-only account**. Paste it yourself; the assistant never reads it.
   7. Press **Save**, then **Check**.

   The button **Open the guide of the provider** on the key step opens only the start page of the Ubiquiti help. Use the link in point 3.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.** Then open https://demo.worldofstatecraft.org/machines . Find the card with UniFi in its heading. Press **Read now**.
8. **Errors.**
   - The page says **The address is not allowed or is not written right.** and below it "The service refused the credential, or the address is not allowed.": in way A the cause can be a wrong account name or password, and the address can be right. Correct the password. Wait two minutes. After a refusal the app does not try the account again for two minutes.
   - "The address answers, but not as this service. Check the address and the port.": a controller that you host yourself often uses port 8443.

---

<a id="svc-snmp"></a>

### Network device (SNMP)

1. **What it gives you.** Watches one router, switch, printer or access point: does it answer, and which ports are up. No Zabbix is needed. Work rows: W-0849, W-0724, W-0739.
2. **Before you start.** You must be able to open the settings page of the device.
3. **At the device.** Each maker has its own page, so no single link exists. Open the address of the device in a browser, for example http://192.168.1.1 .
   1. Find **SNMP**. It is often under Management, Services or Monitoring (not confirmed, the names differ by maker).
   2. Turn on version **2c**, read only.
   3. Set a community word. It is the read password. Use a word that you use nowhere else.
   4. If the device can limit who may ask, allow only the address of the box. Save.
4. **Values to carry.** Address of the device: not secret. Community word: **secret**.
5. **In Statecraft.** Box path, owner of the box only:
   1. Open https://demo.worldofstatecraft.org/connections/services/snmp/setup
   2. On **Who will own it** press **This box**. Press **I did this, next** until you see **Enter the values**.
   3. Box 1: **Address of the device on your network (for example 192.168.1.1)**. Numbers only, no http://.
   4. Box 2: **Port (leave empty for 161)**.
   5. Box 3: **Community word (the read password of SNMP)**. Paste it yourself; the assistant never reads it.
   6. Press **Save**, then **Check**.

   A second device: use "A second device of the same kind" in "Where things are in Statecraft", part 2. Do not use the button **Watch a device (SNMP)** on the Machines page (under **Watch another device or service**). It opens the first device again, and new values replace the first device. The card of an SNMP device on the services page has no **Test connection** button. After you save the second device, check it on https://demo.worldofstatecraft.org/machines with **Read now**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.** and "Connected. The device is named ...". The ports show at https://demo.worldofstatecraft.org/machines
8. **Errors.** "The device did not answer. Check its address, that SNMP is on in it, and the community word.": a wrong community word gives the same message as a device that is off.

---

<a id="svc-cloudflare-which"></a>

### Cloudflare: which of the three values do you need?

Statecraft uses three different Cloudflare values. They go to three different places.

| You want | Value | Where it goes |
|---|---|---|
| A box that writes DNS records and gets certificates | API token, DNS edit | https://demo.worldofstatecraft.org/flows/box-certificates |
| People reach the box from outside | Tunnel token | https://demo.worldofstatecraft.org/flows/reach-box |
| Your own site clears its copy at Cloudflare after you publish | API token, cache purge | https://demo.worldofstatecraft.org/connections/services/cloudflare/setup |

The three guides under /flows/ work the same way. Each screen has the button **Next** at the bottom. The first one or two screens only explain. Press **Next** to pass them.

---

<a id="svc-cloudflare-dns"></a>

### Cloudflare DNS key for a domain

1. **What it gives you.** The box writes DNS records for one domain and proves names for certificates. Work rows: W-0498, W-0824. Only the box that writes the records needs this key.
2. **Before you start.** The domain must be active in your Cloudflare account. To add one: https://developers.cloudflare.com/fundamentals/manage-domains/add-site/ . You must be the owner of the box.
3. **At Cloudflare.** Official steps: https://developers.cloudflare.com/fundamentals/api/get-started/create-token/
   1. Open https://dash.cloudflare.com/profile/api-tokens and sign in. By menu: profile icon at the top right, **Settings**, **User settings**, **API credentials**, **API tokens**.
   2. Press **Create token**.
   3. Type a token name, for example Statecraft DNS.
   4. Under **Policies** choose a template. The texts in Statecraft name the template **Edit zone DNS** (not confirmed on the present page). Without a template: **Start from scratch**, **Start with a Zone policy**, then give DNS the right to edit (permission name not confirmed).
   5. Limit the policy to your one domain (field name not confirmed).
   6. Press **Continue to summary**. Press **Create token**.
   7. Copy the token. It shows one time.
4. **Values to carry.**
   - Domain: not secret. Example: example.org, without www.
   - Token: **secret**. It is on the page after **Create token**.
   - Zone ID: not secret. Only path B asks for it. At Cloudflare open **Domains**, choose the domain, stay on **Overview**, go down to the part **API**, press the copy button at **Zone ID**. Help: https://developers.cloudflare.com/fundamentals/account/find-account-and-zone-ids/
5. **In Statecraft.** Path A is the best one. It tests the key before it keeps it.

   Path A, the guide:
   1. Open https://demo.worldofstatecraft.org/flows/box-certificates . The title is **Certificates of this box**.
   2. Press **Next** on **How a box gets its certificates** and on **Where it stands now**.
   3. At **What do you want to do?** choose **Store the DNS key of a domain**. Press **Next**.
   4. In the box **Domain** type the domain. Press **Next**.
   5. The screen **Make the key at the DNS provider** shows a link to Cloudflare. If you have the token, press **Next**.
   6. On **Paste the DNS key**, the box is **The DNS key**. Paste the token yourself; the assistant never reads it. Press **Keep the key**.

   Path B, the page:
   1. Open https://demo.worldofstatecraft.org/operator/dns . The title is **Names and certificates**.
   2. Go down to the card **Domain keys on this box**, heading **Add a domain key**.
   3. Box 1: **Domain**. Box 2: **Cloudflare zone**. Paste the **Zone ID** here, not the domain name. The label does not say this. Box 3: **Cloudflare key that may change DNS**.
   4. Press **Keep the key**. This page does not test the key.

   Path C, for a person at the terminal of the box: `php artisan mesh:dns-token example.org`. The key must come through a pipe. The command refuses a typed key.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Path A: success is **Done. It is saved.** and "The DNS key of example.org is stored sealed on this box. Nobody sees it again." Path B: the domain shows in the card **Domain keys on this box** with **Key kept, never shown**. This means stored, not tested. A test of a stored key exists only as a command: `php artisan mesh:dns-token example.org --check`. Look for "may change DNS records: yes".
8. **Errors (path A).** The page shows **Not saved.** and **Reason:** with one of these.
   - "The DNS provider shows no zone named ... to this key. Nothing is stored.": the token is for another domain, or the domain is not in this account.
   - "This key may not change the DNS records of ... Nothing is stored. Make a key with the right to edit DNS.": make a new token with DNS edit.
   - "The key is one word of at most 512 characters. Paste it again.": copy only the token.
   - "Only the owner of this box changes its certificates.": sign in as the owner of the box.

---

<a id="svc-box-certificates"></a>

### Certificate service of the box

1. **What it gives you.** The box gets certificates, so a browser trusts its name. Work rows: W-0498, W-0824.
2. **Before you start.** Store the DNS key of the domain first (section above). You must be the owner of the box.
3. **At the provider.** You do nothing. The texts in Statecraft name no provider. The test service that such boxes use is described here: https://letsencrypt.org/docs/staging-environment/
4. **Values to carry.** A contact e-mail address and the domain of the DNS key. No secret.
5. **In Statecraft.** Path A, the guide:
   1. Open https://demo.worldofstatecraft.org/flows/box-certificates . Press **Next** two times.
   2. At **What do you want to do?** choose **Set the certificate service**.
   3. At **Which service?** choose **The test service** for the first run.
   4. Fill in **Contact address** and **Zone for certificate challenges**. The zone is your domain, for example example.org. It is not the Zone ID.
   5. Press **Save the service**.
   6. Open the guide again. Choose **Get the certificate of this box**.
   7. Fill in **Domain** (example.org) and **First part of the name** (home). Together they are home.example.org.
   8. **Address of this box (numbers)**: leave it empty when the name has an address record or a tunnel.
   9. Press **Get the certificate**. Wait. Do not close the page.
   10. When the test works, do steps 1 to 5 again with **The real certificate authority**. Then do steps 6 to 9 again.

   Path B, the page: https://demo.worldofstatecraft.org/operator/dns , card **Certificate service of this box**. Choose under **Which service this box asks**. Fill in **Contact address** and **Zone for certificate challenges**. Press **Save the certificate service**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** The guide says "The certificate for home.example.org is on this box. The box renews it by itself." The page https://demo.worldofstatecraft.org/operator/dns shows it in the card **Certificates on this box** with **Good**. A test certificate makes the browser show a warning. That is correct for the test service.
8. **Errors.**
   - "This box has no certificate service. ...": do steps 1 to 5.
   - "No DNS key for the zone yet. Add it below." (on the page): store the DNS key.
   - "Give the zone for certificate challenges as a domain name, for example example.org.": you typed a Zone ID. Type the domain.

---

<a id="svc-tunnel"></a>

### Cloudflare Tunnel

1. **What it gives you.** People reach the box from outside. No port on the router is open. Work row: W-0539.
2. **Before you start.** A Cloudflare account with your domain in it. You must be the owner of the box.

   **Caution for Demo.** You open Demo at demo.worldofstatecraft.org, so it already has a way in. A new name or token in this form replaces what is saved. Open https://demo.worldofstatecraft.org/node/reach and read the card **How this box is reached now** first. Change nothing there if Demo works. Use these steps for a new box.
3. **At Cloudflare.** Official steps: https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/get-started/create-remote-tunnel/
   1. Open https://dash.cloudflare.com/?to=/:account/tunnels (link not opened, it needs a sign-in). By menu: **Networking**, then **Tunnels**. The texts in Statecraft still say "Zero Trust, then Networks, then Tunnels" and "the type Cloudflared". That is an older menu.
   2. Press **Create a tunnel**. Type a name. Press **Create Tunnel**.
   3. Choose your operating system. The page shows an install command. Do not run it. Copy the whole command. The long text at its end is the token.
   4. Go to **Networking**, **Tunnels** and press your tunnel. Open the tab **Routes**. Press **Add route**. Choose **Published application**. Statecraft calls this a public hostname.
   5. Type the subdomain, for example home. Choose your **Domain**.
   6. In **Service URL** type `http://nginx:80` . Statecraft shows this value on https://demo.worldofstatecraft.org/node/reach as **Service address for the tunnel**, with a copy button.
   7. Press **Add route**.
4. **Values to carry.** Name, for example home.example.org: not secret. Tunnel token or the whole command: **secret**.
5. **In Statecraft.** Path A, the guide:
   1. Open https://demo.worldofstatecraft.org/flows/reach-box . The title is **Reach this box from outside**. Press **Next** on the first two screens.
   2. At **Which way do you want to set up?** choose **A tunnel**.
   3. At **Which name do people use?**, in the box **The name of this box**, type the name, for example home.example.org.
   4. The next screen shows the link to Cloudflare and the service address. Press **Next**.
   5. On **Paste the tunnel token**, the box is **The tunnel token**. Paste the command or the token yourself; the assistant never reads it.
   6. Press **Save and start the tunnel**. Then press **Test it**.

   Path B, the page:
   1. Open https://demo.worldofstatecraft.org/node/reach
   2. Go to the card **Step 2. Save the address and the token here**.
   3. **Way in**: choose **A tunnel**.
   4. **Public address of this box**: type the name without https://.
   5. **Tunnel token, or the whole install command**: paste it. Press **Save**.
   6. In the card **Step 3. The box starts the tunnel** press **Read the state again** until it shows **The tunnel runs.**

   Organization path: none.
6. **Return address.** None.
7. **Check.** On https://demo.worldofstatecraft.org/node/reach go to the card **Step 4. Check the address**. Press **Check now**. Success is **Reachable**.
8. **Errors.**
   - "That does not look like a tunnel token. Copy it again from the dashboard.": copy the whole command again.
   - **Not reachable**: the tunnel does not run, or the name is not the same as at Cloudflare.
   - **Another site answers**: the **Service URL** at Cloudflare is wrong.
   - **Certificate problem**: wait a few minutes. Check again.

---

<a id="svc-cloudflare"></a>

### Cloudflare as a connected service (clear the copy of your site)

1. **What it gives you.** When you publish your site, the box asks Cloudflare to drop its old copies of the pages. Work row: W-1053. The code uses this connection for nothing else. It makes no tunnel and writes no DNS. The texts on the setup page say "The assistant can tell you the state of your domain." No code does that.
2. **Before you start.** Your domain is in your Cloudflare account. Your site in Statecraft uses a name in that domain.
3. **At Cloudflare.** Do steps 1 to 7 of "Cloudflare DNS key for a domain", with one change. At **Policies** choose **Start from scratch**, then **Start with a Zone policy** for your domain. Give it the right to read the zone and the right to purge the cache (permission names not confirmed). Use a user token. Do not use an **Account API token**: the check asks the address for user tokens.
4. **Values to carry.** Domain: not secret. Token: **secret**.
5. **In Statecraft.** Personal path:
   1. Open https://demo.worldofstatecraft.org/connections/services/cloudflare/setup
   2. Press the button with your name. Press **I did this, next** until you see **Enter the values**.
   3. Box 1: **Domain (for example example.org)**. Box 2: **Cloudflare API token**. Paste it yourself; the assistant never reads it.
   4. Press **Save**, then **Check**.
   5. The next card is **Make this box reachable (optional)**. It only points to the tunnel. Press **I did this, next**.
   6. Then open the editor of your site. Go to the card **Edge cache**. In the box **Cloudflare connection** choose this connection. (The address of the site editor was not checked for this file.)

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.** and "The token is valid." The check tests the token only. It does not test the domain. Read the domain again yourself.
8. **Errors.** "Cloudflare refused the token.": make a new user token and paste it again.

---

<a id="svc-own-domain"></a>

### Your own domain

1. **What it gives you.** Your own name, such as example.org, for the box, a site and mail. Work row: W-0498.
2. **Before you start.** You own the domain. You can sign in where its DNS records are. A new domain has two guides: first add it, then change it.
3. **At your DNS provider.** For Cloudflare (menu names not confirmed, the dashboard needs a sign-in):
   1. Open https://dash.cloudflare.com , then **Domains**, and choose the domain.
   2. Open **DNS**, then **Records**.
   3. Add each record that Statecraft shows. Copy **Type**, **Name** and **Value** exactly.
   4. If Statecraft shows a CNAME record, set it to DNS only, not proxied.
4. **Values to carry.** Here the values go from Statecraft to the provider. Statecraft shows each record with **Type**, **Name** and **Value**, each with a **Copy** button. They are not secret.
5. **In Statecraft.** To add a domain:
   1. Open https://demo.worldofstatecraft.org/flows/own-domain . The title is **Use your own domain**. Press **Next** on the first screen.
   2. At **Whose domain is it?** choose the owner. Your organization can be the owner here, if you act for it.
   3. In the box **Your domain** type example.org, without https and www. Press **Add this domain**.
   4. The screen **Make these records** shows "Record 1. This proves that the domain is yours". Make that record at the provider.
   5. Press **Check now**. Then press **Ask for the certificate**.

   To change a domain:
   1. Open https://demo.worldofstatecraft.org/flows/manage-domain
   2. At **What do you want to do?** choose **Let another box host it**, **Stop a box from hosting it**, **Set a short name** or **Remove a domain**.

   The page with everything: https://demo.worldofstatecraft.org/settings/domains (title **Addresses and domains**, card **Domains and certificates**).

   Organization path: no separate page. Choose the organization as the owner in the guide.
6. **Return address.** None.
7. **Check.** On https://demo.worldofstatecraft.org/settings/domains , card **Domains and certificates**, press **Check** at the domain. Success is "The record was found. The domain is proved." The domain then shows **Proved**.
8. **Errors.**
   - "The record was not found. A new record can take some time to appear. Try again later.": wait and check again. Some DNS pages add the domain by themselves. Then type only the short name that Statecraft shows.
   - "The request is saved. This box has no certificate service yet. ...": set the certificate service (section above). Then ask again.

---

<a id="svc-devices"></a>

### Devices on your network: short form

For each device:

1. Open the setup link. Press the button with your name, then **I did this, next** until you see **Enter the values**.
2. Fill in the boxes below. Press **Save**, then **Check**. Success is **It works.**
3. To press Play or On by hand, use "Where you run an action" in "Where things are in Statecraft", part 2.

The box with the address is always **Address of the device on your network (for example 192.168.1.50)**, unless the table says another label. Type numbers only, no http://. The device list of your router shows the address. Give the device a fixed address in the router. Organization path: none. Return address: none.

| Device and setup link | Key | Other boxes | Do this at the device first |
|---|---|---|---|
| **Sonos** https://demo.worldofstatecraft.org/connections/services/sonos/setup | None | None | Sonos app: **Settings**, **General Settings**, **About Your System**, **IP Address**. Help: https://support.sonos.com/en-us/article/check-sonos-system-information |
| **Kodi** https://demo.worldofstatecraft.org/connections/services/kodi/setup | **Kodi web password** (secret; empty when none) | **Port (8080 unless you changed it)**, **Kodi web user name** | Kodi: **Settings**, **Services**, **Control**, **Allow remote control via HTTP**. Set the port, the user name and the password there. Help: https://kodi.wiki/view/Web_interface (found by search; the page blocks an automatic read) |
| **LG television** https://demo.worldofstatecraft.org/connections/services/lg_webos/setup | **Pairing key (leave empty: the television gives it)** | Address label: **Address of the television on your network (for example 192.168.1.60)** | Turn the TV on. Press **Check**. Accept the prompt on the TV with the remote within 30 seconds. The button **Open the guide of the provider** opens a page that does not exist. Do not use it. |
| **Roku** https://demo.worldofstatecraft.org/connections/services/roku/setup | None | None | Address: **Settings**, **Network**, **About** (not confirmed). Control must be on: **Settings**, **System**, **Advanced system settings**, **Control by mobile apps** (from search results of Roku support). Help: https://support.roku.com/article/360000281788 |
| **Shelly**, second generation or later https://demo.worldofstatecraft.org/connections/services/shelly/setup | None. A device with a password does not work. | **Switch number (0 for the first)** | Open the address of the device in a browser. Make sure no password is set. About the password of the device: https://shelly-api-docs.shelly.cloud/gen2/General/Authentication/ |
| **Tasmota** https://demo.worldofstatecraft.org/connections/services/tasmota/setup | None. A web page with a password does not work. | None | Open the address of the device in a browser. It must open with no password. Help: https://tasmota.github.io/docs/Commands/ |
| **WLED** https://demo.worldofstatecraft.org/connections/services/wled/setup | None | None | Open the address in a browser. You see the WLED page. Help: https://kno.wled.ge/interfaces/json-api/ |
| **Denon or Marantz** https://demo.worldofstatecraft.org/connections/services/denon/setup | None | **Port (80, or 8080 on newer models)** | In the setup menu of the receiver, set **Network Control** to **Always On** and read the address under **Information** (names not confirmed; use the manual of your model). |
| **Yamaha MusicCast** https://demo.worldofstatecraft.org/connections/services/musiccast/setup | None | None | On the receiver: Setup menu, **Network**, **Information**, **IP Address**. Example manual: https://manual.yamaha.com/av/18/rxa780/en-US/3839558923.html |

Errors that belong to one device:

- **Denon**: the check gets no answer. Type 8080 in the port box. Press **Save**. Press **Check**.
- **Roku**: the check is refused. Under **Control by mobile apps** open **Network access** and choose Default or Permissive (not confirmed, the words depend on the version).
- **LG**: the app cannot turn on a TV that is fully off.

<a id="svc-hue"></a>

#### Philips Hue bridge

1. **What it gives you.** The lights and rooms of the bridge.
2. **Before you start.** You must be able to press the round button on the bridge. Use a computer for point 3. The button **Open the guide of the provider** opens https://developers.meethue.com/develop/hue-api-v2/getting-started/ . That page shows only a sign-in for a developer account.
3. **At the bridge.** No official page could be read without a sign-in. All names in these steps come from general knowledge and user guides (not confirmed).
   1. Find the address of the bridge in the device list of your router. The Hue app also shows it in the settings of the bridge.
   2. Open `https://<address of the bridge>/debug/clip.html` . The browser shows a warning, because the bridge signs its own certificate.
   3. In **URL** type `/api` . In **Message Body** type `{"devicetype":"statecraft#box"}`
   4. Press the round button on the bridge.
   5. Press **POST** at once. The answer has the word **username** and a long text. That text is the key.
4. **Values to carry.** Address: not secret. The long text: **secret**.
5. **In Statecraft.** Personal path:
   1. Open https://demo.worldofstatecraft.org/connections/services/hue/setup . Press the button with your name. Press **I did this, next** until you see **Enter the values**.
   2. Box 1: **Address of the device on your network (for example 192.168.1.50)**.
   3. Box 2: **ID of the room or zone light group that voice commands switch**. Leave it empty now.
   4. Box 3: **Hue application key**. Paste it yourself; the assistant never reads it.
   5. Press **Save**, then **Check**.
   6. Now get the ID for box 2. Open https://demo.worldofstatecraft.org/connections/services?open=hue . In the card at the top go to **Check that it works**. Press **Try it**. Press **List the light groups**.
   7. Press **Show what the service answered**. Copy the **id** of the group you want. The list shows IDs and no room names. Try one, then test it.
   8. In the same card, in the part **Enter the details here**, paste it in **ID of the room or zone light group that voice commands switch**. Press **Save**. Press **Try it**, then **Room on**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** **It works.** proves the key. **Room on** proves the group ID.
8. **Errors.** "link button not pressed" at the bridge (not confirmed): press the round button, then press **POST** again at once.

<a id="svc-upnp_renderer"></a>

#### Network speaker or TV (UPnP)

Use this only when your device is not in the table. It is the hardest one.

1. **What it gives you.** Play, pause and volume on a UPnP or DLNA player.
2. **Before you start.** A network tool that lists UPnP devices and shows the address of the description file.
3. **At the device.** The description file has an address such as http://192.168.1.50:49152/description.xml . Open it in a browser. Find **controlURL** under **AVTransport** and under **RenderingControl**.
4. **Values to carry.** Five values. None is secret.
5. **In Statecraft.** Personal path: https://demo.worldofstatecraft.org/connections/services/upnp_renderer/setup . The boxes on **Enter the values**, from top to bottom:
   1. **Address of the device on your network (for example 192.168.1.50)**: the numbers.
   2. **Port**: the number after the colon, here 49152.
   3. **Path of the description file, without the first slash**: here description.xml
   4. **AVTransport control path**: the first controlURL.
   5. **RenderingControl control path**: the second controlURL.
   6. Press **Save**, then **Check**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** **It works.** proves only that the description file opens. To test the control paths use **Try it**, then **Read the volume**.
8. **Errors.** "The service answered with 404": the path in box 3 is wrong.

<a id="svc-obs"></a>

#### OBS Studio

**The app has no code that controls OBS now.** It stores the values and does nothing with them. Do not spend time on this connection.

1. **What it gives you.** Nothing yet. The texts promise scene and stream control. No code for it exists.
2. **Before you start.** OBS Studio 28 or later.
3. **At OBS.** On the computer open the menu **Tools**. The project page names the window **obs-websocket Settings**. The texts in Statecraft name it **WebSocket Server Settings** (not confirmed). Turn on the server. The port is 4455. Project page: https://github.com/obsproject/obs-websocket
4. **Values to carry.** Port (4455), not secret. Server password, **secret**.
5. **In Statecraft.** https://demo.worldofstatecraft.org/connections/services/obs/setup . Boxes: **Computer that runs OBS (for example localhost)**, **Port (4455 unless you changed it)**, **WebSocket server password (leave empty when authentication is off)**. Organization path: none.
6. **Return address.** None.
7. **Check.** **Check** always shows **It works.** Below it: "Saved. This service is reached from your own browser, not from the box." It does not test OBS.
8. **Errors.** None. To stream from OBS, enter the stream key of your platform in OBS itself.

---

<a id="svc-n8n"></a>

### n8n

1. **What it gives you.** Your n8n workflows and their recent runs show on the page https://demo.worldofstatecraft.org/workspace/pipelines , read only. The code names no work row at this connection.
2. **Before you start.** A running n8n that you host, or a paid n8n Cloud plan. The n8n page says that the API is not available on the free trial.
3. **At n8n.** Official page: https://docs.n8n.io/connect/n8n-api/authentication . The button **Open the guide of the provider** in Statecraft opens an older address of this page (not checked).
   1. Open your own n8n and sign in.
   2. Open **Instance settings**, then **n8n API**. The texts in Statecraft say "Settings".
   3. Press **Create an API key**.
   4. Type a **Label**. Set the **Expiration**. When you see **Scopes**, choose only reading of workflows and executions.
   5. Copy **My API Key**.
4. **Values to carry.** Address: not secret, for example http://192.168.1.60:5678 . It is in the address bar of your browser. API key: **secret**.
5. **In Statecraft.** Personal path:
   1. Open https://demo.worldofstatecraft.org/connections/services/n8n/setup . Press the button with your name. Press **I did this, next** until you see **Enter the values**.
   2. Box 1: **Address (for example http://192.168.1.60:5678)**.
   3. Box 2: **n8n API key**. Paste it yourself; the assistant never reads it.
   4. Press **Save**, then **Check**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.** Then open https://demo.worldofstatecraft.org/workspace/pipelines . Your workflows show in the card **Outside workflow program**. The runs show in **Runs of the outside program**.
8. **Errors.**
   - "The service answered with 401": the key is wrong or it ended. Make a new key.
   - On the pipelines page: "The outside workflow program did not answer. The routines of this box do not need it.": check that n8n runs and that the box can reach its address.

---

<a id="svc-http"></a>

### Web service (password) and Web service (header)

1. **What it gives you.** The box reads one path of any web service. Use this when your service has no card of its own.
2. **Before you start.** Read the documentation of your service. It names the address, the way to sign in and a test path.
3. **At the provider.** This is your own service, so no link exists. Make an account or a key that can only read.
4. **Values to carry.**
   - Password form: address and user name, not secret. Password, **secret**.
   - Header form: address and header name, not secret. Header value, **secret**.
5. **In Statecraft.** Personal path.

   Password form: https://demo.worldofstatecraft.org/connections/services/http_basic/setup . The boxes on **Enter the values**, from top to bottom:
   1. **Address of the service**. Start with http:// or https://.
   2. **User name**.
   3. **Path to call for the test (for example /health)**.
   4. **Password**. Paste it yourself; the assistant never reads it.
   5. Press **Save**, then **Check**.

   Header form: https://demo.worldofstatecraft.org/connections/services/http_header/setup . The boxes from top to bottom:
   1. **Address of the service**.
   2. **Header name (for example Authorization or X-API-Key)**.
   3. **Path to call for the test (for example /health)**.
   4. **Header value**. For **Authorization** many services want the word Bearer, a space, then the key.
   5. Press **Save**, then **Check**.

   To read a path: open https://demo.worldofstatecraft.org/connections/services?open=http_basic (or `?open=http_header`). In the card at the top go to **Check that it works**. Press **Try it**. Fill in **Path (for example /status)**. Press **Read a path**. The answer shows below the button.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.** Fill in a test path that needs the sign-in. With an empty path the check calls the address itself. It can then pass on a public start page, even with a wrong password.
8. **Errors.** **The service answered, but it refused the key or the password.**: wrong password or key. **The service answered, but it does not know that path.**: correct the test path.

---

<a id="svc-geocoder"></a>

### Address lookup (geocoder)

1. **What it gives you.** A person types a home address and the box finds the point on the map. One connection serves everyone on the box.
2. **Before you start.** You must be the owner of the box. The public Nominatim server needs no account and no key. Its rules: at most 1 request each second, and show the source. https://operations.osmfoundation.org/policies/nominatim/
3. **At the provider.** Nothing to do for the public server. Typed home addresses go to that server. For privacy, run your own. About the search it must offer: https://nominatim.org/release-docs/latest/api/Search/
4. **Values to carry.** Address: https://nominatim.openstreetmap.org , not secret. Key: only for a paid service, **secret**.
5. **In Statecraft.** Box path, owner of the box only:
   1. Open https://demo.worldofstatecraft.org/connections/services/geocoder/setup
   2. On **Who will own it** press **This box**. Press **I did this, next** until you see **Enter the values**.
   3. Box 1: **Address of the service (for example https://nominatim.openstreetmap.org)**. Do not add /search.
   4. Box 2: **Service key (leave empty when the service needs none)**.
   5. Press **Save**, then **Check**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** The box looks up Paris. Success is **It works.**
8. **Errors.** **The service answered, but it does not know that path.**: you added /search to the address. Remove it.

---

<a id="svc-tmdb"></a>

### TMDB film and show details

1. **What it gives you.** Posters, plots and people for your films and shows.
2. **Before you start.** A free TMDB account: https://www.themoviedb.org/signup (link not opened). TMDB says to do the registration of the key on a desktop computer, not on a phone.
3. **At TMDB.** Official pages: https://developer.themoviedb.org/docs/getting-started and https://developer.themoviedb.org/docs/authentication-application
   1. Sign in. Open https://www.themoviedb.org/settings/api . By menu: your account settings page, then the link **API**.
   2. If you have no key, ask for one and accept the terms.
   3. On the same page find **API Read Access Token**. Copy this long text. Do not copy the short **API Key**.
4. **Values to carry.** API Read Access Token: **secret**. It is in the API part of your TMDB account settings.
5. **In Statecraft.** Personal path:
   1. Open https://demo.worldofstatecraft.org/connections/services/tmdb/setup . Press the button with your name. Press **I did this, next** until you see **Enter the values**.
   2. Box 1: **API Read Access Token**. Paste it yourself; the assistant never reads it.
   3. Box 2: **Language of the details (for example en-US). Leave empty for English.**
   4. Press **Save**, then **Check**.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.**
8. **Errors.** **The service answered, but it refused the key or the password.**: you pasted the short API Key. Paste the long **API Read Access Token**.

---

<a id="svc-media"></a>

### Media library

1. **What it gives you.** Music and video from one folder on the box, at https://demo.worldofstatecraft.org/workspace/media
2. **Before you start.** The folder must be on the box, and the app must be allowed to read it. The app runs in a container. It sees only folders that the box shares with it. The standard setup does not share /srv/media, although the page gives it as the example.
3. **At the provider.** None. The person who looks after the box shares the folder with the app. The standard setup has one shared folder for this: the setting `MEDIA_SOURCE_DIR` on the box. The app sees it as `/media-source`, read only.
4. **Values to carry.** The path as the app sees it, for example /media-source . Not secret.
5. **In Statecraft.** Personal path:
   1. Open https://demo.worldofstatecraft.org/connections/services/media/setup . Press the button with your name. Press **I did this, next** until you see **Enter the values**.
   2. Box 1: **Folder on this box (for example /srv/media)**. Type the path as the app sees it.
   3. Press **Save**, then **Check**. No key exists for this service.

   Organization path: none.
6. **Return address.** None.
7. **Check.** Success is **It works.** and "Folder is readable."
8. **Errors.** "That folder is not readable by the app.": the folder is not shared with the app, or the path is the path on the box and not the path in the app.

---

<a id="faults"></a>

## Faults found in the app

Each fault was read in the code on 2026-12-23. Each line gives the place, what the person meets, and the smallest repair. A fault that several groups found is given one time. No fault was repaired for this document. A later repair is named at the start of the group. "Not tested" means that the fault was read in the code and was not tried with a live account.

Short names: `c_personal.json` is `resources/js/i18n/locales/en/c_personal.json`. `ServiceSetup.vue` is `resources/js/Pages/Personal/ServiceSetup.vue`. `Services.vue` is `resources/js/Pages/Personal/Services.vue`. `OrgAccountsSection.vue` is `resources/js/Components/Organizations/OrgAccountsSection.vue`. `OrgAccounts.php` is `app/Services/Organizations/OrgAccounts.php`. `Integrations.php` and `SetupCheck.php` are in `app/Services/Integrations/`. `KeysGuide.php` is `app/Services/Flows/Box/KeysGuide.php`.

### A. Actions such as "Pages I manage" (the cause of the complaint)

**A1. The organization form names a button that the page does not have.**
- Where: `OrgAccountsSection.vue:162` (form field label) and `:116-120` (account buttons); `resources/connectors/facebook.json:16`.
- Meets: The organization form shows the label: run 'Pages I manage' after sign-in to see your Page IDs. The organization page has no such button. The account row has only Test the account, Sign in, Show who used it and Remove.
- Repair: Change the label to "Page ID (the number of your Facebook Page)" and show a link to https://www.facebook.com/help/1503421039731588 . Better: after sign-in, show the Pages as a list to choose from.

**A2. The guided setup has no action button and no link to the actions.**
- Where: `ServiceSetup.vue` (whole template; `:198`, `:218`, `:346-368`, `:389`); the only place is `Services.vue:331-347`; `c_personal.json:4488` (srp_facebook_f_page_id) and `:5870` (srp_instagram_f_ig_user_id).
- Meets: The guide says to run "Pages I manage" on the services page. The guide has no button for it and no link to that page. It ends with "Done, back to Accounts and keys" (/keys). The button is on /connections/services, in the open card, last step "Check that it works", under a closed fold named "Try it". The result is under a second fold "Show what the service answered", as raw text. The same applies to "My account", "Servers I am in", "My sites", "First 25 users" and every other action.
- Repair: Show the actions of the connector in the guide after a good check, as a list to choose from. Or add a link button to /connections/services?open=<key> with the words "Try it: run an action of this service", open the "Try it" list when the page opens this way, and name "Try it" and "Show what the service answered" in the hint.

**A3. An organization account has no control that runs an action.**
- Where: `OrgAccountsSection.vue:115-122`.
- Meets: An account of an organization has only Test the account, Sign in again, the use log and Remove. My channel, My live broadcasts, My stream keys, My account, My stream key, My profile and My sites run only on the person's own card at /connections/services. A guide step that says "run" an action cannot be done for an organization account. An officer cannot look up an ID from there. The page does not say so.
- Repair: Add a "Try it" part to each signed-in account, with a route that runs a non-internal read action through OrgAccounts::client. Until then, name on the card the provider page that shows the same value.

### B. Accounts of an organization

Repaired on 2026-12-23: B1 to B18. An organization now uses the same guided setup as a person: `/connections/services/<service>/setup?owner=organization&id=<organization>`.
The mechanism is in `app/Services/Integrations/ConnectGuides.php` and `ConnectGuideDesk.php`. The text of each guide is in `resources/guides/connect`. The entries below say what was wrong before.
Three entries are repaired with a statement, not with a new function: B10 (WhatsApp is connected by a person), B11 (Google and Microsoft can only be tested), B16 (LinkedIn posts on the profile of the officer).

**B1. An organization account cannot be changed after it is added.**
- Where: `OrgAccounts.php:377` (update takes only name and uses); `app/Http/Controllers/Organizations/OrgAccountsController.php:64-71`.
- Meets: The label says to fill in the Page ID after sign-in. No field and no server action takes the Page ID or the Instagram account ID later. The person must remove the account and add it again.
- Repair: Let update() accept the plain settings (config) of the service, and show those boxes with a Save button at each account.

**B2. The organization sign-in to Meta ends after a short time.**
- Where: `OrgAccounts.php:365` (finish); compare `app/Services/Integrations/OAuthAccounts.php:106`; `OrgAccounts.php:780-785` and `:670`.
- Meets: The organization sign-in stores the first Meta token as it came. LongLivedTokens::exchange is called only on the personal path. Meta gives no renewal token, so when the first token ends (Meta: 1 hour for Threads, hours for Facebook) the account answers "The provider ended the sign-in. An officer connects the account again." Planned posts fail.
- Repair: In OrgAccounts::finish pass the answer through LongLivedTokens::exchange($spec, $config, client secret, answer) before payload(), as the personal path does.

**B3. After the sign-in the officer lands on Overview.**
- Where: `OrgAccounts.php:323` (callbackFor); `app/Http/Controllers/Organizations/OrgAccountsController.php:57`.
- Meets: After the sign-in at the provider, or when the sign-in does not start, the officer lands on the first view of the organization. The result line shows there. The account, its test button and its uses are in the section Accounts and payments.
- Repair: Redirect to '/organizations/'.$organizationId.'?section=accounts' in both places.

**B4. A refused organization sign-in gives no reason.**
- Where: `OrgAccounts.php:328`; compare `app/Http/Controllers/Personal/ServicesController.php:288-290`.
- Meets: When the provider refuses an organization sign-in, the page says only "The provider did not approve the connection." The personal path also shows the reason that the provider gave.
- Repair: Add the error_description of the request to the sentence, as the personal path does.

**B5. The step "Who will own it" opens the wrong part of the organization.**
- Where: `app/Http/Controllers/Personal/ServicesController.php:106`.
- Meets: In the guided setup, the card of an organization opens /organizations/<id>, the Overview. Nothing there says where to add the account, and the chosen service is lost.
- Repair: Add ?section=accounts#org-accounts to the href. A further step is to pass the service id, so the form opens with that service chosen.

**B6. The organization form gives no help to find the values.**
- Where: `OrgAccountsSection.vue:158-168`; `OrgAccounts.php:86-99` (services() sends no scopes, console link or hints); `app/Services/Organizations/OrgKeyServices.php:58-63`.
- Meets: The form shows the return address as plain text with no Copy button. It does not show the permissions the app needs, a link to the provider console, or a note that says where each value is. For a stream key it shows only the box label and "Paste it below". The personal guide shows all of these.
- Repair: Send docs, the console link of setupRecipes.json, the scopes and the field hints with OrgAccounts::services(). Show them in the form, with the existing words srp_<id>_f_<field> under each box and a Copy button at the return address.

**B7. The ticks of the service before stay.**
- Where: `OrgAccountsSection.vue:62-66` with `:22`.
- Meets: The ticks under "What the account may be used for" are kept when the service changes. A person looks at a "(stream key)" service or "Discord bot" first, then chooses YouTube, Twitch, TikTok or X. Read the account is off, so Test the account answers that the organization has not allowed the account for Read the account (`OrgAccounts.php:508`).
- Repair: In pickService(), set form.uses to service.value.uses when it exists, else to the four default uses.

**B8. The text above the form is false for key services.**
- Where: `c_personal.json:5784` (oac_add_help).
- Meets: The text says that each service needs an app registration and a sign-in. This is false for the stream keys and the other key services in the same list.
- Repair: Say: "Some services need an app registration and a sign-in. Others need only a key. Choose a service to see what it needs."

**B9. Accounts added with a key have no test.**
- Where: `OrgAccounts.php:506`; `OrgAccountsSection.vue:116`.
- Meets: Accounts added with a key (Telegram bot, Discord bot, Discord webhook, Mastodon access token) have no test button for an organization. A wrong token is accepted and shows as added.
- Repair: For telegram, discord_bot and mastodon, call getMe, /users/@me and verify_credentials with the stored key and show "Test the account".

**B10. WhatsApp is not offered to an organization.**
- Where: `app/Services/Organizations/OrgKeyServices.php:17-42` (no whatsapp entry); `OrgAccounts.php:88` (only sign-in services are offered; whatsapp uses a token).
- Meets: WhatsApp is not in the Service list of the organization page. An organization cannot connect its own business number. The assistant sends only from a person's own connection.
- Repair: Say on the organization page that WhatsApp is connected by a person, or add a whatsapp key service together with a sender that uses it.

**B11. Google account and Microsoft account are offered but do nothing.**
- Where: `OrgAccounts.php:84-88` (services()).
- Meets: OrgAccounts is used only by posting, streaming and the shared callback. No code copies the calendar, contacts or mail of an organization's account. The officer can only sign in and test. The form text "calendar, contacts and the inbox" says more.
- Repair: State in the form that the account can only be tested now, or add google and microsoft to NOT_OFFERED (line 49) until the copy exists.

**B12. Discord account and Pinterest are offered with "Publish posts".**
- Where: `OrgAccounts.php:88` with `app/Services/Publishing/Platforms/PlatformServices.php:18`.
- Meets: The organization list offers "Discord account" and "Pinterest" with "Publish posts" ticked. Discord account maps to no platform, and Pinterest has no sender. Neither can post.
- Repair: Say "reads only, cannot post" in the text of these two services and tick only "Read the account" for them.

**B13. Search Console of an organization can never be chosen for a site.**
- Where: `OrgAccounts.php:49` (NOT_OFFERED) and `:84-103` (services); `app/Services/Sites/SiteSearchServices.php:160-166` (choices).
- Meets: An organization can connect Search Console in its section Accounts and payments, but the site editor lists only the personal connections of the editor.
- Repair: Add search_console to NOT_OFFERED, or let choices() also list the accounts of the organization that owns the site.

**B14. "Stream live" is offered for TikTok.**
- Where: `resources/connectors/tiktok.json` (no 'stream' part); `OrgAccountsSection.vue:22` and `:168-171`.
- Meets: The organization form offers "Stream live" for TikTok and ticks it by default. A TikTok account is never a place for a broadcast (`app/Services/Broadcast/StreamTargets.php:57` needs a stream part), and no text says so.
- Repair: Offer "Stream live" only for services that have a stream part. Add to the TikTok description: "For a live stream, use Stream target (RTMP)."

**B15. "Give and take roles" is off when a Discord bot is added.**
- Where: `app/Services/Organizations/OrgKeyServices.php:24-25`.
- Meets: The bot then shows as "(not allowed for roles)" and cannot be chosen for a level. The add form does not say this.
- Repair: Add one line under the uses of the Discord bot: tick this for the roles of member levels.

**B16. A LinkedIn account of an organization posts on the profile of the officer.**
- Where: `app/Services/Publishing/Platforms/LinkedInAdapter.php:57`.
- Meets: The post goes out as urn:li:person of the officer who signed in, so on a personal profile. No page says this.
- Repair: Say it in the LinkedIn text of the organization form and in the setup text, until posting to a company page exists.
- State: repaired. The guide asks for a Page or a profile, and each post names its destination before the approval.

**B17. The section is named Accounts and payments, but payments are not connected there.**
- Where: `resources/js/i18n/locales/en/c_orgspace.json:4` (sec_accounts); `resources/js/Pages/Organizations/OrgDetail.vue:808-821`.
- Meets: Stripe and PayPal cannot be connected there. The section shows only the payment handles and pay buttons that exist already, and no link to set up payments.
- Repair: Add a link "Set up payments of this organization" that opens /connections/payments with the organization selected.

**B18. "Connect a payment provider" for an organization selects the person.**
- Where: `resources/js/Components/Organizations/LevelPrices.vue:84`; `KeysGuide.php:273-274`; `app/Http/Controllers/Personal/PaymentsController.php:48`.
- Meets: The link opens the Payments page with the person selected. The person can save the Stripe key under their own name, and the organization still has no provider.
- Repair: Accept owner_type and owner_id in the address of the Payments page, select that holder, and add them to both links.

### C. Meta: Facebook, Instagram, Threads, WhatsApp

**C1. The sign-in does not ask for business_management.**
- Where: `resources/connectors/facebook.json:25` and `resources/connectors/instagram.json:25` (scopes).
- Meets: The Meta changelog for version 17 says /me/accounts leaves out Pages linked to a business account unless the person gave that permission. The code calls version 21. For a Page in a business portfolio, "Pages I manage" can answer with an empty list and Instagram can report that no account is linked. The effect on this account was not tested.
- Repair: Add business_management to both scope lists. Tell the person to sign in again. Show a plain sentence when the list is empty.

**C2. The Page ID label says "to go live on", but posts need it too.**
- Where: `resources/connectors/facebook.json:16`; `c_personal.json:4488`; `app/Services/Publishing/Platforms/FacebookAdapter.php:47`.
- Meets: The hint says to leave it empty at first. Without it each post fails with "Choose the Page to post to: enter its Page ID on the connections page."
- Repair: Label: "Page ID (needed to post and to go live)". Say in the hint where Facebook shows it.

**C3. The check passes with an empty or wrong Page ID.**
- Where: `resources/connectors/facebook.json:21` (ping '/me'); `OrgAccounts.php:513-520` (check).
- Meets: Check answers "It works. The service answered." and Test the account answers "... answered." when the Page ID is empty or wrong. The person learns of the fault only at the first post or broadcast.
- Repair: For facebook, when page_id is set also read /{page_id}?fields=id,name and show the Page name. When it is empty, say that the Page ID is missing.

**C4. The box is named "Client ID of your app". Meta says "App ID".**
- Where: `resources/connectors/facebook.json:11`, `instagram.json:11`, `threads.json:11`.
- Meets: Meta names the value "App ID", and "Threads app ID" for Threads. The organization form shows no hint under the box (`OrgAccountsSection.vue:162-164`), so the person can paste the Facebook App ID for Threads.
- Repair: Labels: "App ID of your Meta app" and "Threads app ID (not the App ID of the Meta app)".

**C5. "Open the guide of the provider" opens a page for programmers.**
- Where: `resources/connectors/facebook.json:6` (docs), shown by `ServiceSetup.vue:283`; `c_personal.json:4484`, `:4515`, `:4606`.
- Meets: The step text says "The guide of the provider shows each screen". For Facebook the link opens the manual login flow page for programmers. The text says "allowed redirect address" and "client ID". Meta's own guide says Redirect URI under Facebook Login for Business, Settings, and App ID.
- Repair: Set docs to https://developers.facebook.com/documentation/pages-api/create-an-app and name the Meta menu path (Facebook Login for Business, Settings) in the step text.

**C6. The Meta services have no help document on the box.**
- Where: `resources/js/lib/setupHelp.json` (services: google, microsoft, tunnel, cloudflare, texts, model, youtube_key only); `ServiceSetup.vue:107` and `:288`.
- Meets: The guide shows no help button for the five Meta services.
- Repair: Add entries for facebook, facebook_key, instagram, threads and whatsapp from this document.

**C7. The Facebook Live guide stops before the last click.**
- Where: `c_personal.json:4493` (srp_facebook_key_done).
- Meets: The guide says to choose Facebook in "Broadcast this room" and stops there. The Facebook help page says the person must also click "Go live now" at Facebook. Without that click the public sees nothing.
- Repair: Add: "Then open Facebook Live Producer, wait for the picture and click Go live now."

**C8. The WhatsApp guide does not state the 24-hour rule.**
- Where: `app/Services/Outside/ChannelSend.php:115-117` and `:125`; `c_personal.json:4641` (srp_whatsapp_done).
- Meets: The guide says the box sends messages when you ask it to. The code sends free text only. Meta takes free text only within 24 hours after the person wrote to the number. The refusal says only "The messaging service refused the message. Nothing was sent."
- Repair: State the 24-hour rule in the guide text, and show the reason Meta gives in the refusal.

### D. Video: YouTube, Twitch, TikTok, stream keys

**D1. The first-broadcast guide knows only the person's own stream key.**
- Where: `KeysGuide.php:38`, `:343-358`, `:371-392`.
- Meets: The guide knows only youtube_key, twitch_key, facebook_key and rtmp of the person. A person who connected the YouTube or Twitch account by sign-in, or whose organization holds the key, is told that it is not connected. After a broadcast through the YouTube or Twitch account the test says that no room was sent to this place, because the service 'youtube' is not equal to 'youtube_key'.
- Repair: Map each choice to a list of services (youtube: youtube_key and youtube; twitch: twitch_key and twitch). In account(), also read StreamTargets::accounts(), which includes the organization accounts. Accept any service of the list in streamCheck().

**D2. The guide step "Save the stream key" has no way back.**
- Where: `KeysGuide.php:350` (the page link has no ?back=) with `ServiceSetup.vue:187-198`.
- Meets: The setup page ends with "Done, back to Accounts and keys", not "Back to the guide". The person must find the guide again.
- Repair: Build the page link as '/connections/services/'.$provider.'/setup?back='.rawurlencode('/flows/first-broadcast'), as BundleGuide.php:80 does.

**D3. "Saved. Next: check that it works." shows where no check exists.**
- Where: `Services.vue:146` and `:323`; `c_personal.json:620`.
- Meets: The step Check that it works is hidden for services with 'reach'. This applies to a stream key, SNMP and OBS. After Save the page still says "Saved. Next: check that it works." No "Test connection" button is there. SNMP has a real test (`Integrations.php:275`) that only the guided setup reaches.
- Repair: Hide the part only for reach 'browser' and 'stream'. Show "Saved." when no test exists. For reach 'stream', say that the key is saved and the first broadcast tests it.

**D4. The check of a stream key shows Connected.**
- Where: `app/Http/Controllers/Personal/SetupRecipesController.php:30` with `SetupCheck.php:44-46` and `ServiceSetup.vue:68` and `:247`.
- Meets: The check of a stream key answers that nothing is known yet (no_test) with ok true. The controller stores 'ok', so the card The connection shows Connected and "Last check: It worked". The person believes that the provider accepted the key.
- Repair: When the reason is no_test, keep last_status empty, so the state is "Saved, not checked".

**D5. The notes say that Google shows the Client secret later. It does not.**
- Where: `c_personal.json:4656` (srp_youtube_f_secret) and `:4410` (srp_google_f_secret).
- Meets: The note says that the page of the client shows the Client secret. Google shows the full secret only when the client is made, then only its last four characters (https://support.google.com/cloud/answer/15549257). A person who returns later cannot copy it.
- Repair: Say: "Google shows the Client secret one time, when you make the client. Copy it then. If you lost it, open the client and press Add Secret."

**D6. The Google setup for YouTube is one step with one link.**
- Where: `c_personal.json:4651` and `:4653` (srp_youtube_need, srp_youtube_app_b); `resources/js/lib/setupRecipes.json` (youtube: one read step, console https://console.cloud.google.com/apis/credentials).
- Meets: It gives no link to turn on the YouTube Data API. It does not mention the test users. It does not say that a sign-in in Testing ends after seven days.
- Repair: Split it into three read steps, each with its link: turn on the API (https://console.cloud.google.com/apis/library), sign-in screen and test user (https://console.developers.google.com/auth/branding and https://console.developers.google.com/auth/audience), make the client (https://console.developers.google.com/auth/clients).

**D7. A 403 answer tells the person to make a new key.**
- Where: `SetupCheck.php:69-86` (401 and 403 both give 'refused', line 81) with `Integrations.php:271`.
- Meets: A 403 answer gives "it refused the key or the password. Make a new key". The ping keeps only the status number and drops the words of the provider. When the cause is at the provider (for example a service that is off in the project), a new key does not help.
- Repair: Keep the provider's error message in the ping answer and show it. For 403, use words that say the permission or the service can be off at the provider.

**D8. The TikTok step says "client ID".**
- Where: `c_personal.json:4612` (srp_tiktok_app_b).
- Meets: TikTok and the box on the next step say "Client key". The step does not name Login Kit, where the return address goes, or Content Posting API, Direct Post and the target users of a sandbox.
- Repair: Write "Client key". Name Login Kit for the return address, Content Posting API with Direct Post, and Target users in Sandbox settings.

**D9. The YouTube text says that the box manages live broadcasts.**
- Where: `resources/connectors/youtube.json:5`; `c_personal.json:4654` (srp_youtube_done).
- Meets: The sign-in asks only for youtube.readonly and youtube.upload, and the connector has only read actions for broadcasts.
- Repair: Say "reads your live broadcasts and stream keys, and uploads videos".

**D10. With several streams, the first one is always used.**
- Where: `resources/connectors/youtube.json:57-58`.
- Meets: A broadcast through the YouTube account always uses the first stream in the answer (items.0). No page lets the person choose or shows which one is used.
- Repair: State on the card that the first stream key of the channel is used. A later step is a choice of the key.

**D11. A server address that ends in "/" gives two slashes.**
- Where: `app/Services/Broadcast/StreamTargets.php:150` and `:167` with `:176` (valid); `resources/connectors/rtmp.json` (url {server}/{key}).
- Meets: The form check accepts it, so the person gets no warning. It was not tested if a provider refuses such an address.
- Repair: Remove the slash at the end of the server address before the address is built, in address() and formProblem().

### E. Social

**E1. Mastodon by sign-in works for about one hour.**
- Where: `app/Services/Integrations/OAuthAccounts.php:283` (also `OrgAccounts.php:783`).
- Meets: Then the page says that no account is signed in. The code sets an end time of 3600 seconds when the answer has no expires_in, and it returns no token when there is no refresh_token. Mastodon gives neither. Confirmed in the code. Not tested with a live account.
- Repair: When the answer has no expires_in and no refresh_token, store a far end time (or none) and treat the token as valid until the provider refuses it.

**E2. The check can fail for a good Discord webhook.**
- Where: `resources/connectors/discord_hook.json:10` (ping is empty; used at `Integrations.php:311`).
- Meets: The Check button can say "It does not work yet". The empty ping makes the HTTP client call the webhook address with a slash at its end. The writer saw a different Discord answer with the slash on a made-up address. Not tested with a real webhook.
- Repair: Call the full address with no added slash when ping is empty.

**E3. The Discord roles guide links to a card that is not shown.**
- Where: `KeysGuide.php:120`.
- Meets: The guide "Link levels to Discord roles" sends the officer to /organizations/<id>#org-accounts. `OrgDetail.vue:808` shows the accounts card only with ?section=accounts. The page opens on Overview and the card is not there.
- Repair: Use /organizations/<id>?section=accounts#org-accounts.

**E4. A good check says "It works. It works."**
- Where: `ServiceSetup.vue:358` with `c_personal.json:4345` and `:4354`.
- Meets: A good check shows "It works. It works. The service answered." The bold word and the reason say the same thing.
- Repair: Change srp_reason_ok to "The service answered."

**E5. "Open the X console" opens an old address.**
- Where: `resources/js/lib/setupRecipes.json:1388`.
- Meets: The button opens https://developer.x.com/en/portal/dashboard . The help of X names https://console.x.com as the Developer Console. The old address answered the desk with code 402.
- Repair: Set the console of x to https://console.x.com .

**E6. The work row for Discord roles points to the personal bot.**
- Where: `docs/plans/ui/tools/work.json:53212-53213` (W-1106 op_step and op_link).
- Meets: The step tells the operator to paste the bot token at /connections/services/discord_bot/setup. That saves a personal bot. The role link reads only the bot accounts of the organization (`OrgDiscordRoles.php:268`), so the page still says "The organization has no Discord bot account yet".
- Repair: Point the step and the link to the organization, section "Accounts and payments", and name the use "Give and take roles".

**E7. The officer form for roles is in a fold with a member name.**
- Where: `resources/js/i18n/locales/en/c_zo_sites.json:28` and `:40` (shown by `resources/js/Components/Organizations/DiscordRoles.vue:60` and `:78`, placed on `resources/js/Pages/Organizations/Mine.vue:87`).
- Meets: The officer form that links levels to roles is inside a fold named "Discord role of your level", on My organizations. OrgDetail.vue has no word 'discord', so the organization page has no link to it. The text "Add one on the organization page" is not a link.
- Repair: Name the fold "Discord roles of the levels" for officers, link "Add one" to ?section=accounts, and link from the organization page to the fold.

**E8. The Bluesky text says that the box can post.**
- Where: `c_personal.json:4466`.
- Meets: The last step for Bluesky says the box can "post for you". app/Services/Publishing/Platforms has no Bluesky sender and the connector has no post action.
- Repair: Change the text to: The box can read who you are at Bluesky. It cannot post there.

**E9. A refused login is reported as a wrong address.**
- Where: `SetupCheck.php:59` (message from `Integrations.php:298`); `app/Services/Integrations/ConnectorTemplates.php:179-212`.
- Meets: A refused Bluesky handle or app password, or a wrong UniFi account name or password, gives "The address is not allowed or is not written right". The person corrects the address, which is right.
- Repair: Split the message: one for a refused credential (reason 'refused') and one for an address that is not allowed (reason 'address').

**E10. The LinkedIn steps do not name the products.**
- Where: `c_personal.json:4531` and `:4533`.
- Meets: The steps name only the return address, the client ID and the secret. The products "Share on LinkedIn" and "Sign In with LinkedIn using OpenID Connect" are not named. The sign-in asks for openid, profile and w_member_social, and LinkedIn answers "Invalid scope" without them. The need step does not say that an app needs a LinkedIn Page.
- Repair: Name both products, the tab Products and the LinkedIn Page in the text.

**E11. The Reddit text does not name the approval.**
- Where: `c_personal.json:4568` and `:4570`.
- Meets: The text says "You need a Reddit account". The n8n guide says Reddit closed self-service access in November 2025 and asks for approval first. The text also does not name the app type.
- Repair: Add the approval step and the app type to the text.

**E12. The Telegram text says that the box reads messages to the bot.**
- Where: `resources/connectors/telegram.json:5` (and `c_personal.json:4603`).
- Meets: The connector has only the actions "About the bot" and "Send a message". "Send a message" asks for a Chat ID, and no page shows the number of a private chat.
- Repair: Add a GET action "Messages to the bot" with the path /getUpdates, or say in the label that a public channel is written as @yourchannel.

**E13. The personal Discord bot has no field for a fixed channel.**
- Where: `resources/connectors/discord_bot.json:8`.
- Meets: The organization bot has one (`OrgKeyServices.php:24`). DiscordAdapter.php:68 reads the setting channel_id. The person must type the channel ID in each post, and the setup page does not say so.
- Repair: Add an optional field channel_id to the connector.

### F. Money and search

F1 to F9 were repaired in the code after this document was written. The text of each fault stays as the record of what was found.

**F1. The Stripe card does not say which payload format to choose.**
- Where: `c_personal.json:6303` (pay_how_stripe); `app/Services/Payments/Providers/StripeProvider.php:196`.
- Meets: The Stripe help marks Thin as recommended. The code reads only data.object of a snapshot event, so another format gets the answer 200 and records nothing. Renewals and refunds are lost without an error.
- Repair: Add to pay_how_stripe: For the payload format, choose Snapshot, not Thin.

**F2. The Stripe card names a "restricted key".**
- Where: `c_personal.json:6303` (pay_how_stripe).
- Meets: The Stripe help names the button Create secret key, with the permissions on the screen Assign permissions to your key. In a sandbox the ready sk_test_ key is enough. The card does not say that.
- Repair: Name the button Create secret key and its permissions screen, and say that the ready sk_test_ key is enough in a sandbox.

**F3. The Payments page says Connected for a key that was never tried.**
- Where: `resources/js/Pages/Personal/Payments.vue:111` (payState).
- Meets: The mark says Connected as soon as a signing value is stored. The page has no Check or Test button. A wrong key shows only when somebody pays.
- Repair: Show "Saved, not checked" in place of Connected, or add a Check button that makes one read call with the key.

**F4. The guide names a kind "Gift" that the page does not have.**
- Where: `KeysGuide.php:303`.
- Meets: The guide says: Make a pay button of the kind "Gift" first. The Payments page has no field named kind and no word Gift. It has the checkbox: This is a donation. The giver chooses the amount. The mark on the button is Donation.
- Repair: Write: Add a pay button and select "This is a donation. The giver chooses the amount."

**F5. The guide promises a QR code.**
- Where: `KeysGuide.php:305`; `resources/js/i18n/locales/en/c_flow_keys.json:100` (tp_use_button_d).
- Meets: Payments.vue (lines 319-326) shows only the address and Copy.
- Repair: Show a QR code beside the address, or remove the words about the QR code.

**F6. "Look for it now" passes while the webhook is wrong.**
- Where: `KeysGuide.php:322-338` (moneyCheck); `app/Services/Payments/PaymentButtons.php:325`.
- Meets: The check succeeds from any payment report. A report is also written when the payer returns from the provider. Renewals and refunds then fail later. It also accepts an old payment.
- Repair: Record when a signed notice arrives and report it in the check, or tell the person to look at Event deliveries at Stripe.

**F7. The Search Console steps do not name the test user.**
- Where: `c_personal.json:6168` and `:6170` (srp_search_console_need, srp_search_console_app_b).
- Meets: The steps do not say to add a test user, and do not say that Google ends the sign-in after seven days while the app has the status Testing. The person is refused or loses the connection each week.
- Repair: Add one step: Audience, Test users, Add users, Save, with the link https://console.developers.google.com/auth/audience , and the seven-day rule.

**F8. The need for a verified domain shows too late.**
- Where: `resources/js/i18n/locales/en/c_zo_sites.json:13` (ss_figures_note); `app/Services/Sites/SiteSearchServices.php:314-316`.
- Meets: The person makes a Google app and signs in, and only then reads that figures need a verified host name of the site's own.
- Repair: Add to ss_figures_note: The site needs its own verified domain. Set it in the card Your own domain first.

**F9. The check of Site analytics always says "It works."**
- Where: `Integrations.php:288`; `SetupCheck.php:69-73`; `c_personal.json:6166` (srp_site_analytics_f_measurement_id).
- Meets: The answer is the same when the measurement id has the wrong form. The note under the field says that the box checks its form. The person finds the fault only in the site editor, where the name ends with (the measurement id is not valid).
- Repair: Test the form with SiteAnalytics::PATTERN in the save or the check of this service, and do not say It works for a service that the box cannot reach.

### G. Accounts, phone, mail and models

**G1. The check for Twilio can fail with right values.**
- Where: `Integrations.php:368` (base address at `:241`).
- Meets: The check asks Twilio at .../Accounts/<SID>/.json. Twilio documents .../Accounts/<SID>.json. The check can answer "The service answered, but it does not know that path." Read in the code. Not tested with a live account.
- Repair: Give texts the full account address, https://api.twilio.com/2010-04-01/Accounts/<SID>.json , in the check. Add a test that pins the address sent.

**G2. The check of a model can fail with the example endpoint of the field.**
- Where: `Integrations.php:350` (label with the example https://api.anthropic.com/v1 in catalog(), entry 'model').
- Meets: The check sends only the key as a Bearer value to <endpoint>/models. The Claude documentation (https://platform.claude.com/docs/en/api/overview) lists the header anthropic-version as required for a direct request, and anthropic-workspace-id for a key with the scope Organization. The check sends neither. The check can fail with "The check did not pass." Read in the code and the documentation. Not tested with a live key.
- Repair: Send anthropic-version when the endpoint host is api.anthropic.com, or check with one small chat request in the format the assistant uses. Pin it with a test.

**G3. The check of a model does not test the model name or the credit.**
- Where: `Integrations.php:350` with `resources/js/i18n/locales/en/c_setuphelp.json:81-82` (model_wrong1, model_wrong2).
- Meets: The check reads only the list of models. The help page says that the check reports the model name and the credit.
- Repair: Look for the model name in the returned list and report when it is missing. Correct the help text about credit.

**G4. The model key text does not say which scope a Claude key needs.**
- Where: `c_personal.json:4453` (srp_model_key_b).
- Meets: By the Claude documentation, a key with the scope Organization needs the value anthropic-workspace-id with each request, and the page has no field for it.
- Repair: Say: at Scope, choose one workspace.

**G5. One check has three names.**
- Where: `c_personal.json:215`, `:4325`, `:5764`.
- Meets: Test connection (connected services page), Check (setup page), Test the account (organization).
- Repair: Use one name on the three pages.

**G6. The main button reads "Skip this step".**
- Where: `ServiceSetup.vue:388`.
- Meets: On the steps Enter the values, Sign in and Check the connection, the main button at the bottom reads "Skip this step" until the step is done. It stands where "I did this, next" stood on the step before. A person who taps it passes the step with nothing saved.
- Repair: Show Skip this step as a plain link, and only where the step can be left out.

**G7. A message names a button that does not exist.**
- Where: `Integrations.php:267` (also `SetupCheck.php:62`).
- Meets: The message says "Use Connect account." No button has that name. The buttons are "Sign in to (service)", "Sign in again" and, on the connected services page, "Connect again".
- Repair: Name the real button in the message.

**G8. The Twilio last step does not name the page that turns on the number.**
- Where: `c_personal.json:4430` (srp_texts_done).
- Meets: The last step says "Open Texts to see them." New texts and calls do not come to this box until the person taps "Send its calls and texts to this box" on /outside, card Phone numbers.
- Repair: Add the sentence and a link to /outside#twl-title.

**G9. The list "Twilio credential" shows every stored credential.**
- Where: `app/Services/Outside/TwilioNumbers.php:62`.
- Meets: The list shows every stored credential the person may use, not only those of the kind Twilio. A wrong choice fails later.
- Repair: Filter the list by the credential type twilio.

**G10. The softphone step names no program.**
- Where: `c_personal.json:4433` (srp_phone_bridge_b).
- Meets: The step says to start the softphone service. It gives no link. The repository holds only the client side (header X-Jarvis-Token, GET /status). The person cannot continue.
- Repair: Supply and link the program, or say that most people use a Twilio number on /outside, with a link.

**G11. The mail step says "Open Connections".**
- Where: `c_personal.json:4708` and `:4719` (srp_mail_imap_store_b, srp_mail_smtp_store_b); `resources/js/lib/setupRecipes.json` node.mail_imap and node.mail_smtp, href /connections.
- Meets: The page that opens has the title Keys and vault, and it opens at the top, not at the form Save secret.
- Repair: Use the title Keys and vault, and link to /connections#add-secret.

**G12. The stored mailbox credential shows only after a reload.**
- Where: `ServiceSetup.vue:61` (and `:146`, no reload for a node recipe).
- Meets: After the person stores a credential in the other tab and comes back, the page still says that there is none until it is loaded again.
- Repair: Reload the list when the page gets the focus again, and choose the first entry when none is chosen.

**G13. The mail last step gives no link.**
- Where: `c_personal.json:4713` and `:4724` (srp_mail_imap_done, srp_mail_smtp_done).
- Meets: The last step says to connect the mailbox "on the mail page".
- Repair: Link to /workspace/inbox#mbx-h, card Your mailboxes.

**G14. The speech and translation accounts must be switched on in another place.**
- Where: `c_personal.json:10456` and `:10462` (srp_speech_to_text_done, srp_translation_done).
- Meets: The last step does not say that the account must be switched on at /connections, card Transcription and translation services.
- Repair: Name "Use my speech to text account" and "Use my translation account", with a link to /connections#cns-transcript-services.

**G15. The example model whisper-1 has an end date.**
- Where: `Integrations.php:58`.
- Meets: OpenAI lists whisper-1 as deprecated with the shutdown date 26 February 2027 and names gpt-transcribe as the replacement.
- Repair: Change the example after one test with gpt-transcribe.

### H. Home and network

**H1. The OBS connection does nothing.**
- Where: `c_personal.json:4561` (srp_obs_done); `resources/connectors/obs.json`; `Integrations.php:288`; `SetupCheck.php:40-50`.
- Meets: The text says "Your browser can switch scenes and start a stream in OBS from this box". A search of app and resources/js finds no OBS client code (no 4455, no obs-websocket). The check returns ok for every 'reach: browser' service, so the guided setup shows "It works."
- Repair: Hide the OBS card until the control exists, or change the text to "Not built yet" and return the reason 'no_test' for reach 'browser'.

**H2. The check of a second account is not reliable.**
- Where: `Integrations.php:259`, `:354`, `:357`, `:363` and `:368` (ping compares the full key, not Integrations::base).
- Meets: A second account has a key such as home_assistant.cabin or zabbix.work. The check then asks only for '/' and takes any success answer as connected, so a wrong token can show "Connected." A second media folder (media.x) always gets "The address is not allowed."
- Repair: In ping(), set $base = self::base($provider) once and use $base in every service comparison and in the path list. Keep $provider for load() and client().

**H3. "Watch a device (SNMP)" replaces the first device.**
- Where: `app/Http/Controllers/Personal/MachinesController.php:140`; `resources/js/Pages/Personal/Machines.vue:137-143`.
- Meets: "Watch another device or service", then "Watch a device (SNMP)", opens /connections/services/snmp/setup, the setup of the first SNMP device. New values replace the first device. The same applies to a second UniFi or Zabbix.
- Repair: When a source of that kind is saved, link to /connections/services?open=<kind>, where "Add another account" is, or make a new key first.

**H4. The note for a second device speaks of a sign-in.**
- Where: `c_personal.json:3372` (mac_add_note); `Services.vue:366`.
- Meets: For a second speaker, lamp or SNMP device the page says "The new account uses the same settings. You only sign in with the other account." No sign-in exists for these services. The new entry holds the copied address of the first device, and nothing says to change it.
- Repair: For services without a sign-in show: "The new entry starts with the same values. Change the address, then press Save."

**H5. The box "Cloudflare zone" needs the Zone ID.**
- Where: `resources/js/i18n/locales/en/c_boxpages.json:71-72` (dns_zone_label, dns_zone_hint); `resources/js/Pages/Operator/Dns.vue:61-63`.
- Meets: The box is sent as zone_id. The label and the hint do not say ID, so a person types the domain name.
- Repair: Label it "Zone ID at Cloudflare". Hint: "At Cloudflare open Domains, your domain, Overview, the part API, Zone ID." Or remove the box and let the app ask Cloudflare, as the guide does.

**H6. "Keep the key" on the DNS page stores a key without a test.**
- Where: `app/Http/Controllers/Federation/FederationConsoleController.php:493-504` compared with `app/Services/Federation/DnsKeyIntake.php:27-44`.
- Meets: "Keep the key" on /operator/dns stores any text and then shows "Key kept, never shown". The guide tests the same key first (zone visible, may edit DNS). The page has no button that tests a stored key. Only the command mesh:dns-token --check does.
- Repair: Call DnsKeyIntake::store from setBrokerCredential and show its message in the form.

**H7. The tunnel steps use old Cloudflare names.**
- Where: `c_personal.json:1710`, `:1711`, `:1713` and `:4667`; `resources/js/i18n/locales/en/c_setuphelp.json` (tunnel_step2, tunnel_step3, tunnel_step5).
- Meets: The steps name "Zero Trust, then Networks, then Tunnels", the type "Cloudflared" and "public hostname". The Cloudflare page read on 2026-12-23 names Networking, Tunnels, Create a tunnel, Create Tunnel, then the tab Routes, Add route, Published application, Service URL. It names no connector type.
- Repair: Write the new names and keep the old name in brackets.

**H8. The token steps use an old Cloudflare menu path.**
- Where: `c_personal.json:4393` (srp_cloudflare_token_b); `c_setuphelp.json` (cloudflare_step1).
- Meets: The steps say "open your profile, then API Tokens". The Cloudflare page now gives profile icon, Settings, User settings, API credentials, API tokens.
- Repair: Write the new menu path. The link of the console button (dash.cloudflare.com/profile/api-tokens) can stay.

**H9. The Cloudflare check never reads the domain.**
- Where: `c_setuphelp.json` (cloudflare_wrong1); `Integrations.php:363-366`.
- Meets: The help says "The check says that the domain is not found". The check calls only /user/tokens/verify. A wrong domain passes the check.
- Repair: In ping(), also ask /zones?name=<zone> and answer "Cloudflare shows no domain of that name to this token."

**H10. The Cloudflare card says more than the connection does.**
- Where: `Integrations.php:25` (catalog 'does'); `c_personal.json:4398` (srp_cloudflare_done); `c_setuphelp.json` (cloudflare_intro, cloudflare_after, cloudflare_step2); `app/Services/Sites/SiteEdgeCache.php:27`, `:202-209`.
- Meets: The card says "Your domain and the tunnel that makes this box reachable from outside" and the last step says "The assistant can tell you the state of your domain." The only code that uses this connection is the purge of the site cache. No assistant code names Cloudflare. The help recommends the template "Edit zone DNS", which does not give the purge right that the one real use needs.
- Repair: Change the three texts to: "Clears the copies of your site at Cloudflare when you publish." Name the needed rights: read the zone, purge the cache. Add a link to the site editor, card "Edge cache".

**H11. The UniFi guide button opens the start page.**
- Where: `resources/connectors/unifi.json:6`; `resources/js/lib/setupRecipes.json` (unifi, step 'key', link).
- Meets: The button "Open the guide of the provider" opens https://help.ui.com/ and not the page about keys.
- Repair: Use https://help.ui.com/hc/en-us/articles/30076656117655 (a search lists it as the official API article; the automatic read answered 403).

**H12. The LG guide button opens a missing page.**
- Where: `resources/connectors/lg_webos.json:7`.
- Meets: The documentation link answered 404 Not Found on 2026-12-23.
- Repair: Replace the link with a page that exists, or remove 'docs' from the file so no button shows.

**H13. The Hue key step gives no method.**
- Where: `resources/connectors/hue.json:5`; `c_personal.json:4509` (srp_hue_key_b).
- Meets: The key step sends the person to the Hue guide for the method. That link opens only a developer sign-in page (confirmed 2026-12-23). The step gives no address and no text to send.
- Repair: Write the steps in the app, or add a button "Get the key from the bridge" that asks the bridge after the person presses its round button.

**H14. The Hue group ID has no pick list.**
- Where: `c_personal.json:4511` (srp_hue_f_group_id); `resources/connectors/hue.json` (action 'groups').
- Meets: The person must type the ID of a light group. The note says the Hue app or the bridge lists it. It does not name the action "List the light groups" under "Try it", which is the way in this app. The answer shows IDs with no room names.
- Repair: Name that action and its page in the note, or show a pick list as the TV step of Home Assistant does.

**H15. The example folder /srv/media is not shared with the app.**
- Where: `Integrations.php:55` ('media' field label 'Folder on this box (for example /srv/media)'); `c_personal.json:4449`; `docker-compose.yml:78-81`.
- Meets: The shared folder is /media-source. A person who follows the example gets "That folder is not readable by the app."
- Repair: Use the shared path /media-source as the example, or share one media folder at /srv/media.

**H16. The n8n steps use an old name and do not name the result page.**
- Where: `resources/js/lib/setupRecipes.json` (n8n, step 'key', link https://docs.n8n.io/api/authentication/); `c_personal.json:4420` and `:4423`.
- Meets: The key step says "open Settings and find the n8n API". The n8n page now says "Instance settings", then "n8n API". The last step says "The box shows your workflows and recent runs" and does not name the page. The page is /workspace/pipelines, cards "Outside workflow program" and "Runs of the outside program".
- Repair: Write "Instance settings (older versions: Settings)". Set the link to https://docs.n8n.io/connect/n8n-api/authentication . Add a link to /workspace/pipelines on the finish step.
