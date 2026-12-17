# Set up the assistant on a TV

Written by `scripts/learn/write_setup_docs.mjs` from the text of the app. Do not edit by hand.
The app shows the same guide on the Learn page at `/learn?guide=assistant-tv`.

A TV or another large screen shows the app and the assistant. It pairs with the node by a short code. It never needs your password.

## What you need

1. A screen with a web browser, or a small Linux computer connected to the TV.
2. The address of this node, reachable from the screen.
3. Your phone or computer, signed in to this node, to approve the code.

## Steps

1. On the screen, open the address of this node followed by /pair. A Linux box can start straight into that page with the install script below.
2. The screen shows a short code.
3. On your phone or computer, open Settings, then Apps and devices. Under Pair a device, type the code and select Find the device.
4. Under What this device may do, pick Screen. Give the screen a name and a room, and choose who owns it. Then select Pair this device.
5. Wait a few seconds. The screen opens by itself.

Commands to run on the box:

```sh
sudo sh scripts/install-kiosk-display.sh my-kiosk.conf
```

## Check that it works

1. At level S3, a screen of a household opens on Who is using this display. A member picks their name and unlocks with a display PIN or a passkey. A visitor picks Screen guest.
2. The remote works: the arrows move between tiles, and OK presses the one in focus.

## What it may do

1. At level S2 it shows only what the household shares, as a guest screen.
2. At level S3 it shows everything, after a member signs in with a display PIN or a passkey.
3. A guest may ask the assistant questions about the shared items. Nothing a guest says is kept.

## What it may not do

1. A voice or a face never signs a person in on the screen.
2. The locked area never opens on a shared screen.
3. When you remove the device under Apps and devices, it stops working at once and shows a new code.

## Pages it uses

- Connect this screen: `/pair`
- Apps and devices: `/settings/interfaces`
- Who is using this display: `/display`
- Sign-in security: `/connections/security`
