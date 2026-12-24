# Install Docker

The app runs inside Docker. Docker is a free program that runs the parts of the app in separate
boxes, called containers. Install Docker once. Then run the install script of the app again.

The install script installs Docker by itself on Debian, Ubuntu and Raspberry Pi OS, after it asks
you. This page is for every other case: you answered No, or your computer is a Windows PC or a Mac,
or your Linux does not use apt, or the computer has no internet.

You need about 10 GB of free disk space for Docker and the app.

## Windows 10 and 11

1. Open https://www.docker.com/products/docker-desktop/ and download Docker Desktop for Windows.
2. Run the file you downloaded. Keep the choice "Use WSL 2". Restart the computer when it asks.
3. Open Docker Desktop from the Start menu. Accept its terms if you agree with them.
4. Wait until the window says "Engine running".
5. Open PowerShell in the folder that holds `get-started.ps1` and run:

   ```
   powershell -ExecutionPolicy Bypass -File .\get-started.ps1
   ```

Docker Desktop must be open each time the app runs. In its settings you can let it start when you
sign in.

## macOS

1. Open https://www.docker.com/products/docker-desktop/ and download Docker Desktop for Mac.
   Choose "Apple chip" for an M1, M2, M3 or newer Mac. Choose "Intel chip" for an older Mac.
2. Open the file you downloaded and drag Docker to Applications.
3. Open Docker from Applications. Accept its terms if you agree with them.
4. Wait until the menu bar icon says "Docker Desktop is running".
5. Open Terminal in the folder that holds `get-started.sh` and run:

   ```
   bash get-started.sh
   ```

## Linux and Raspberry Pi

The app needs two things: Docker Engine and Docker Compose version 2.

### Debian, Ubuntu and Raspberry Pi OS

The install script does this for you when you answer Y. With `bash get-started.sh --yes` it asks nothing and
takes the default answer of every question. A light install may leave out the map data with `--no-map-data`; you
can get it later in the app, on the page Tools to add. To install Docker by hand:

```
sudo apt-get update
sudo apt-get install -y docker.io docker-compose docker-buildx git curl openssl python3
sudo systemctl enable --now docker
sudo usermod -aG docker $USER
```

Sign out and sign in again, so your account can use Docker. Then check it:

```
docker info
docker compose version
```

If `docker compose version` says the command is unknown, install the package
`docker-compose-plugin` instead of `docker-compose`.

### Fedora, Arch and other Linux systems

Install Docker Engine and the Compose plugin from the signed package source of your system. The
steps for each system are at https://docs.docker.com/engine/install/. Then run:

```
sudo systemctl enable --now docker
sudo usermod -aG docker $USER
```

Sign out and sign in again. Check it with `docker info` and `docker compose version`.

### A Raspberry Pi

Use a 64-bit system (Raspberry Pi OS 64-bit). A Pi with 1 GB or 2 GB of memory gets the light
install of the app. An SD card works. A USB disk or an SSD lasts longer.

## A computer with no internet

Copy the packages on a computer that has internet, then carry them over on a USB stick.

### Debian, Ubuntu and Raspberry Pi OS

On a computer with internet and the same system version and processor type (amd64 or arm64):

```
mkdir docker-packages && cd docker-packages
apt-get download $(apt-cache depends --recurse --no-recommends --no-suggests \
  --no-conflicts --no-breaks --no-replaces --no-enhances \
  docker.io docker-compose docker-buildx | grep '^[a-z]' | sort -u)
```

Copy the folder `docker-packages` to the computer with no internet and run:

```
sudo dpkg -i docker-packages/*.deb
sudo systemctl enable --now docker
sudo usermod -aG docker $USER
```

### Windows and macOS

Download the Docker Desktop installer on a computer with internet. Copy the file to the other
computer and run it there, as in the steps above.

### The app itself

The app also downloads its own parts (the container images) on its first start. On a computer
with internet that has the app running, save them:

```
docker compose pull
docker save $(docker compose config --images) -o cga-images.tar
```

Copy `cga-images.tar` and the app folder to the other computer, then load the images:

```
docker load -i cga-images.tar
```

## Then

Run the install script again. It finds Docker and goes on.

- Linux, Raspberry Pi and macOS: `bash get-started.sh`
- Windows: `powershell -ExecutionPolicy Bypass -File .\get-started.ps1`

If Docker is installed but the script says it is not running:

- Windows and macOS: open Docker Desktop and wait until it says it is running.
- Linux: run `sudo systemctl start docker`. If you just ran `usermod`, sign out and sign in first.
