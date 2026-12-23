# Install Statecraft on a cloud machine (Azure, Google Cloud, AWS)

Last changed: 2026-12-23.

This is the one path from nothing to the first start screen of Statecraft on a rented machine.
Each provider has a thin script. All three give the machine the same first-boot file, so the box is
the same everywhere.

| Provider | Script | Row |
|---|---|---|
| Microsoft Azure | `scripts/install/cloud/azure.sh` | W-1040 |
| Google Cloud | `scripts/install/cloud/gcp.sh` | W-1041 |
| Amazon Web Services | `scripts/install/cloud/aws.sh` | W-1042 |

The first-boot file is `scripts/install/cloud/first-boot.sh`. The machine runs Debian 13.

## State

- The first-boot file ran on a Debian 13 cloud image in a virtual machine on 2026-12-23,
  in parts and with two memory settings by hand. The times are below.
- The three provider scripts passed their tests against stand-ins for the provider programs.
- No script ran in a real account yet. That run waits for a sign-in by the account owner.

## What you need

| Part | Why |
|---|---|
| An account at the provider, with a way to pay | The machine costs money from the first step until you remove it. |
| The program of the provider: `az`, `gcloud` or `aws` | The script calls it. You sign in yourself, in your own terminal. |
| A name you own, such as `earth.example.org` | The certificate and the chat need it. It can never be changed on this box. |
| An SSH key | It lets you into the machine. Make one with `ssh-keygen -t ed25519`. |
| A terminal with bash | On Windows use Git Bash or WSL. |

## The steps

The commands show Azure. For the others write `gcp.sh` (with `--project my-project`) or `aws.sh`.

1. Get the code: `git clone --depth 1 https://github.com/CosmopolitanCoalition/fair-constitution-app.git`
   and go into the folder.
2. See every step first. This needs no account and changes nothing:

   ```bash
   bash scripts/install/cloud/azure.sh create --host earth.example.org --dry-run
   ```

3. Sign in, in your own terminal: `az login`, `gcloud auth login`, or `aws configure sso`.
4. Make the box:

   ```bash
   bash scripts/install/cloud/azure.sh create --host earth.example.org
   ```

   The script names the cost and asks you to type the name of the box.
5. The script gets a fixed address and prints three records. Make them where your domain is managed.
   The script waits for them (30 minutes, `--dns-minutes` changes it) and then makes the machine.
6. The machine installs and builds everything. The script waits and says when the first start screen
   answers.
7. Open `https://earth.example.org/first-start` and make your account.
8. Let everybody in:

   ```bash
   bash scripts/install/cloud/azure.sh open --host earth.example.org
   ```

**Why step 8 exists.** The first person who opens a new box becomes its owner. A public address is
found by strangers within minutes. So until you say `open`, only your own network address reaches
the pages. The script refuses `open` while the box has no owner.

A command that stopped can run again. It goes on with the parts that are there.

| Command | What it does |
|---|---|
| `create` | Makes the box. |
| `open` | Lets everybody reach the pages, after your account exists. |
| `owner` | Your own network address changed: lets the new one in. |
| `status` | Shows the machine, its disk and its address. |
| `remove` | Deletes the machine, the disk with all its data, and the address. It cannot be undone. |

`--arch arm64` makes the box on an ARM machine. `--machine` and `--data-gb` change the size.
`--help` lists every option.

## What the box has

| Part | Size |
|---|---|
| Machine | 4 processors, 16 GB of memory |
| System disk | 32 GB |
| Data disk | 128 GB. The app, its database and the containers are here. |
| Open to everybody from the start | 80 (certificate check), 7881 and 7882 (calls) |
| Open to your own address only, until `open` | 443, 8448. SSH (22) stays with your own address. |

A data disk that already holds Statecraft is used as it is. No other disk is ever formatted.

## The cost for each month

List prices in US dollars for a box that runs all the time (730 hours), read on 2026-12-23. Tax,
traffic and disk operations are not in the numbers. The script prints the total before it starts.

| Part | Azure, eastus | Google Cloud, us-central1 | AWS, us-east-1 |
|---|---|---|---|
| Machine, amd64 | `Standard_D4as_v5` 125.56 | `e2-standard-4` 97.84 | `t3a.xlarge` 109.79 |
| System disk 32 GB | 2.40 | 3.20 | 2.56 |
| Data disk 128 GB | 9.60 | 12.80 | 10.24 |
| Fixed address | 3.65 | 3.65 | 3.65 |
| **Total, amd64** | **141.21** | **117.49** | **126.24** |
| Machine, arm64 | `Standard_D4ps_v5` 112.42 | `t2a-standard-4` 112.42 | `t4g.xlarge` 98.11 |
| **Total, arm64** | **128.07** | **132.07** | **114.56** |

Sources:

- Azure: the public price list, <https://prices.azure.com/api/retail/prices>
- Google Cloud: <https://cloud.google.com/products/compute/pricing/general-purpose>,
  <https://cloud.google.com/compute/disks-image-pricing>, <https://cloud.google.com/vpc/network-pricing>
- AWS: <https://aws.amazon.com/ec2/pricing/on-demand/>, <https://aws.amazon.com/ebs/pricing/>,
  <https://aws.amazon.com/vpc/pricing/>

A stopped machine still costs money for its disks and its address. Only `remove` ends the cost.

## The time of each step

Measured on 2026-12-23 on the Debian 13 cloud image (arm64) in a virtual machine with 3 GB memory
and 3 cores on a Raspberry Pi 5. The machines of the scripts are larger. Their times are not
measured yet.

| Step on the machine | Time |
|---|---|
| 1 Check | under 1 second |
| 2 Data disk | 1 second |
| 3 Docker and the small programs | 3 minutes |
| 4 The code | 18 seconds |
| 5 Build and start every part, first try from nothing | 23 minutes, then it stopped at the interface build for too little memory |
| 5 again, with the images already built | 3 minutes 33 seconds |
| 6 Memory sizes | 6 seconds |
| 7 The first start screen answers | 1 second |
| After a restart of the machine | the page answered in 55 seconds |

The stop came from the small memory of the test machine. `deploy.sh` now stops the background
workers for the interface build when memory is short. On the 3 GB machine the build also needed
`DEPLOY_BUILD_MB=2700` and swap for the containers (`CGA_MEMSWAP=20g`). The machines of the scripts
have 16 GB. The run went on after a power-off and ended at the first start screen over https, with
a certificate of the box itself. The system disk held 1.5 GB and the data disk 6.1 GB at the end.

A run writes its own times in two files:

- `statecraft-cloud-<name>-steps.tsv` in the folder you started the script from (the steps at the provider).
- `/var/lib/statecraft-cloud/steps.tsv` on the machine (the steps of the install, in seconds).

## When something stops

| What you see | What to do |
|---|---|
| The script waits for the names | Make the three records. The certificate comes by itself after they answer. |
| The first start screen does not answer | `ssh <account>@<address> sudo journalctl -u statecraft-first-boot -n 40`. The account is `statecraft`, on AWS `admin`. |
| A step on the machine stopped | `sudo systemctl restart statecraft-first-boot.service`. It goes on after the last finished step. |
| The page does not open from another place | Your network address changed. Run `owner`, or `open` when your account exists. |
