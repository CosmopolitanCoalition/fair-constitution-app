# Make a Cloudflare tunnel

Written by `scripts/learn/write_setup_help.mjs` from the text of the app. Do not edit by hand.
The app shows this document at `/help/setup/tunnel`.

A tunnel lets your phone reach this box when you are away. No port on your router is open.

Open Cloudflare Tunnel: https://one.dash.cloudflare.com/

## What you need

- A domain name you own.
- A Cloudflare account that manages this domain. A free account is enough.

## Steps

1. Sign in at Cloudflare. If your domain is not there yet, add it and follow the steps of Cloudflare to change its name servers.
2. Open Zero Trust, then Networks, then Tunnels.
3. Choose Create a tunnel, then the type Cloudflared. Give the tunnel a name you will know.
4. The page shows an install command. Do not run it. Copy the command. The long text at its end is the token.
5. Add a public hostname to the tunnel. This is the name people use for this box, for example home.example.org.
6. As the service of that hostname, choose the type HTTP and paste the service address that this box shows. Then save.
7. Go back to the guide on this box and paste the token. The box starts the tunnel by itself.

The company can change the names on its pages. Look for the closest name.

## What works after this

The box answers at its name from anywhere. People still sign in.

## When it does not work

- The test says that nothing answers: wait two minutes and test again.
- The test says that another computer answers: look at the service address of the hostname in the tunnel.
- The box says that the text is no token: copy the whole command again.

Go to the setup on this box: `/flows/reach-box`
