# Statecraft

**Software for a computer that you own. It keeps your own life, your household, your organizations and your community in order, and it links with the computers of other people when both sides agree.**

Statecraft is also called the Cosmopolitan Governance App (CGA). It is free and open source, made by
[The Cosmopolitan Coalition of United Earth](https://cosmopolitancoalition.org/).

> ⚠️ **This is an early version.** No outside party has checked its security, and it has not been proven
> in real use. **Do not use it for real elections or real decisions of a government.** Keep a second
> copy of everything that matters to you. There is no warranty (see [LICENSE](LICENSE)).

**See it first:** the demo node is at [demo.worldofstatecraft.org](https://demo.worldofstatecraft.org). Its people are made up.

**Meet us:** development meetings are live streams on Wednesdays in January 2027. The
[events page](https://cosmopolitancoalition.org/events/) has the dates and the links.

## What you can do with it

| Space | Some of the things in it |
|---|---|
| **Your own tools** | Calendar, tasks, notes, contacts, mail, messages, calls, files, a safe place for keys, and an assistant you can talk to |
| **Household** | Members and guests, shared lists and files, the screens and speakers of your home |
| **Organizations** | Businesses, nonprofits, parties and informal groups: members, boards, agreements, money, worker seats |
| **Community** | Residency, elections, legislatures, executives and courts, for more than 950,000 places from a neighborhood to the planet |

The assistant can do only what you may do. You can use Statecraft by touch, with a mouse, with a
keyboard, or by voice, on a phone, a tablet, a computer or a TV.

- [**All features**](docs/FEATURES.md)
- [**How it works**](docs/HOW_IT_WORKS.md): the goals, how an election or a law goes from start to end, and how the boxes link
- [**The rules it follows**](https://cosmopolitancoalition.org/cosmopolitan-template/): A Fair Constitution (Cosmopolitan Template)

We work on one question: *how do we get eight billion people to get along?*
[The mission, the name and who decides](docs/MISSION_AND_NAME.md) says what cannot be changed, how the organizations behind Statecraft are governed so that no single person can control them, and who may use the name and the seal.

## Install it

A computer that runs Statecraft is called a **node**, or a box. You need one computer. You do not need to
know programming.

| Your computer | Way | What happens to the computer |
|---|---|---|
| A spare PC | [USB stick](docs/INSTALL.md#a-usb-stick-for-a-pc) | Statecraft becomes its system. **The disk you choose is erased.** |
| A Raspberry Pi | [Card](docs/INSTALL.md#a-card-for-a-raspberry-pi) | The Pi starts Statecraft from the card. |
| The Windows, Mac or Linux computer you use every day | [One command](docs/INSTALL.md#on-the-computer-you-use-every-day) | Statecraft runs beside your other programs, inside Docker. |

The full steps are in the [**install guide**](docs/INSTALL.md). It also says how to add a second box, how to
reach your box from outside your home, and what to do when something does not work.

## Your data stays with you

Your data is on your box. Another box gets data from it only when an owner agreed to that. Your box asks
for no account with us. An outside service, such as mail or payments, is used only when you connect it.

## Languages

The interface has 76 languages. English is the source. 41 languages were translated in full in December
2026 **by a computer model**. The other 34 hold older machine text, and their newer texts are in English.
Computer programs checked all of them for missing parts. **No person has read any of them from start to
end yet.** The [translation status](docs/i18n/TRANSLATION_STATUS.md) has one line for each language, and it says
how you can correct a text.

## Accessibility

[Accessibility](docs/ACCESSIBILITY.md) says which standards the pages are tested against, how, and what is
still missing.

## Map data and films

The map of the world comes with the USB stick and with the Raspberry Pi card: the borders, the population
and the election districts. A box that was installed with the one command can get the same data from
another box, or it can build it from the public sources ([how](docs/DATA_ACQUISITION.md)). The learning films
are not part of the install. The page `/videos` of your box can download them.

## For developers

- [`docs/README.md`](docs/README.md) lists every document. [`CLAUDE.md`](CLAUDE.md) has the standing rules of the code.
- The app is Laravel 12, Vue 3, PostgreSQL with PostGIS, and Redis, in Docker containers.
- `./deploy.sh --help` shows the options of an install without questions, for servers.
- For the live interface server, set `COMPOSE_PROFILES=dev`, `APP_ENV=local` and `APP_DEBUG=true` in `.env`, then run the start command again.
- Notes for hosts that change their size, for films and for the map import: [`docs/operator/HOST_NOTES.md`](docs/operator/HOST_NOTES.md).
- An issue or a pull request is welcome. Please do not write a security fault in a public issue: tell us through the [contact page of the Coalition](https://cosmopolitancoalition.org/engage/).

## Links

- [The Cosmopolitan Coalition of United Earth](https://cosmopolitancoalition.org/) and [its pages about Statecraft](https://cosmopolitancoalition.org/world-of-statecraft/)
- [Events](https://cosmopolitancoalition.org/events/), [take part](https://cosmopolitancoalition.org/engage/), [Discord](https://cosmopolitancoalition.org/discord/)
- [Cosmopolitan Party](https://cosmopolitanparty.org/)

## License

Statecraft is open source: see [LICENSE](LICENSE). The licences of all packages, maps and other content are in
[docs/LICENSES.md](docs/LICENSES.md).

The code is free for everybody. The names "Cosmopolitan Coalition" and "Cosmopolitan Party", the logos and the seal are
for those who share the mission: see [the name](docs/MISSION_AND_NAME.md#the-code-is-free-the-name-has-a-condition).
