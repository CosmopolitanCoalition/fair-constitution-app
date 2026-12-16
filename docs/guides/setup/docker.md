# Install Docker

Written by `scripts/learn/write_setup_docs.mjs` from the text of the app. Do not edit by hand.
The app shows the same guide on the Learn page at `/learn?guide=docker`.

The app runs inside Docker. Docker is a free program that runs the parts of the app in separate boxes, called containers. Install it once, then run the install script of the app again.

## What you need

1. A computer with Windows 10 or 11, macOS, Linux or a 64 bit Raspberry Pi system.
2. About 10 GB of free disk space for Docker and the app.
3. An account on the computer that may install programs.

## Steps

1. On Debian, Ubuntu and Raspberry Pi OS, run the install script and answer Y when it asks to install Docker.
2. On another Linux, install Docker Engine and the Compose plugin from the package source of your system.
3. On Windows or a Mac, download Docker Desktop from the Docker website, install it and open it.
4. Wait until Docker says it is running.
5. Run the install script of the app again. It finds Docker and goes on.

Commands to run on the box:

```sh
docker info
docker compose version
bash get-started.sh
```

## Check that it works

1. The command docker info answers without an error.
2. The command docker compose version shows version 2 or newer.

## What it may do

1. Docker may download the parts of the app the first time the app starts.
2. Docker may start the app again when the computer starts.

## What it may not do

1. Docker does not send your data anywhere. The app keeps it on this computer.
2. Docker does not give the app access to your other files.

## Pages it uses

- Set up this node: `/setup/bootstrap`
- Found the instance: `/setup`
