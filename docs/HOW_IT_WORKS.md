# How Statecraft works

Statecraft is also called the Cosmopolitan Governance App (CGA). This page explains it in three parts:

1. [The goals](#1-the-goals)
2. [The community tools and their flows](#2-the-community-tools-and-their-flows)
3. [How the systems work](#3-how-the-systems-work)

**Read this first.** This is an early version. Do not use it for real elections, real decisions or real personal data. No outside party has checked its security. This page describes the code, not experience from real life.

Other pages: [the list of features](FEATURES.md), [how to install](INSTALL.md), [accessibility](ACCESSIBILITY.md), [translation status](i18n/TRANSLATION_STATUS.md), [licenses](LICENSES.md).

## 1. The goals

**A fair way to share power.** The project asks one question: for a given population, which ways of sharing power would the most people call the fairest? The project's answer is a written set of rules, [A Fair Constitution (Cosmopolitan Template)](https://cosmopolitancoalition.org). Statecraft turns those rules into working software. On this page we call them "the Constitution".

**Tools that people own.** The software runs on a computer that you own. It gives you a space for home, work and community. You sign in once for all of them.

**Nodes that help each other.** A computer that runs Statecraft is called a **node**, or a box. Nodes can link to each other. Privacy is the default.

## 2. The community tools and their flows

A **place** is any area with its own government: a neighborhood, a city, a country or the whole planet. The code calls it a jurisdiction. Places sit inside larger places.

Every official act is a **form**. The software checks each form in the same order:

1. Does this person have the role for this act? For some acts of an office, the person must also finish a short training first. Voting and candidacy never need training.
2. Does the act obey the fixed rules?
3. If yes, the act is done, and it is written in a permanent record in the same step.
4. If the rules refuse the act, the refusal and its reason are written in the record too.

### The fixed rules

No vote can change these rules in a running community. They are in the code.

| Rule | Value |
|---|---|
| How a legislature is elected | Ranked votes that give each group its fair share of seats (STV with the Droop quota, explained below) |
| Seats in one voting district | 5 to 9 |
| Meeting quorum (the members who must be present) | More than half of all serving members |
| Supermajority (a larger majority for important acts) | Counted from all serving members. It is always at least one vote more than a simple majority. A body of one or two members must agree fully. The starting value is two thirds. |
| Longest time between meetings | 90 days |
| Longest emergency power | 90 days for each declaration or renewal |
| Condition to vote or to be a candidate | Residence in the place, and nothing else |
| Cost of a civic act | None. A form that carries a fee is refused. |
| Longest term of an appointed judge or official | 10 years |
| Smallest number of judges elected in one race | 5 |
| Inventions and works of a public corporation | Always free for everyone to use |

An absent member is still counted, so an absence has the same effect as a "no". Some districts cannot reach 5 seats, because a place cannot always be divided evenly. The software marks them as exceptions.

A legislature can change other numbers, inside limits. These are the starting values:

| Setting | Starting value | Limit |
|---|---|---|
| Time between general elections | 60 months | 60 months at most |
| Size of a supermajority | two thirds | more than half, up to all members |
| Wait before a home is confirmed | 30 days | 1 to 365 days |
| Signatures for a petition | 5 % of the residents | 0.01 to 100 % |

**One exception.** The person who sets up a new world chooses the starting values. The setup page accepts some values outside these limits, for example fewer than 5 seats in a district. When the setup is complete, only an act of a legislature can change a value, and then the limits apply.

### How a person becomes a resident

1. You make an account. An account is open to any person. The owner of a node can also allow accounts by invitation only.
2. You say where your home is.
3. The node confirms your home. With the starting setting this happens at once, and nobody checks it. The owner can choose another way: the owner confirms people, residents vouch for each other, or everybody waits the set number of days.
4. You are now a resident of that place and of every larger place around it.
5. You can vote and be a candidate in all of them. No other test is allowed.

If location points are used to confirm a home, they stay out of the permanent record. The node deletes them after the home is confirmed.

With the starting setting a person could give a false home. This is one reason not to use it for a real election.

### How an election goes from the call to the seat

STV means "single transferable vote". You put candidates in order: first choice, second choice and so on. A candidate needs a set number of votes to win a seat. That number is the **Droop quota**: the valid votes divided by the seats plus one, rounded down, plus one. With 100 votes and 4 seats the quota is 21. If your candidate has more votes than needed, or is out of the race, your vote moves on to your next choice.

1. **The call.** A clock in the software starts each general election. No official can skip it. Only a law that changes the time between elections can move it. In a new place, the first confirmed resident starts the first government and its first election.
2. **The races.** The place is divided into districts of 5 to 9 seats, or it votes as one district when it is small.
3. **Candidates.** Any resident can stand. An election board checks one thing only: that the person is a resident.
4. **Approval.** Residents mark every candidate they accept. They can change their mind. This period lasts at least 30 days with the starting setting. After an election, the approval period for the next one opens at once. The pages show only totals.
5. **Finalists.** The candidates with the most approvals go on. The starting number is three finalists for each seat.
6. **Ranking.** Residents rank the finalists. The starting setting is 14 days. Each person has one ballot in each race.
7. **The count.** The software counts with STV. The same ballots always give the same result, on any computer.
8. **Certification.** The election board confirms the result. In a new place, the operator of the node acts for a first, temporary board until the place has its own board.
9. **The seat.** The winners get their seats and their terms start. The clock for the next election starts too.

```mermaid
flowchart LR
    A[Clock calls the election] --> B[Candidates stand]
    B --> C[Residents approve]
    C --> D[Finalists]
    D --> E[Residents rank]
    E --> F[Count with STV]
    F --> G[Board certifies]
    G --> H[Winners get their seats]
```

**When a seat becomes empty,** the software counts the old ballots again without that member. The new winner takes the rest of the term. If nobody can take the seat, a special election follows, between 90 and 180 days later with the starting settings.

**How the ballot is kept secret.** The software keeps two separate records. One says that you voted. The other holds your ranking, closed with a key, and has no name on it. Ballots are mixed in groups before they are stored. You get a receipt with a code to check that your ballot is there. During the ranking period the node opens the ballots once a day to count the first choices. It shows only totals, and only when there are at least 20 ballots. After the count it publishes the rankings without names, so that others can count again.

This protection has limits:

- The node holds the key. The operator of the node could open the ballots.
- The approval marks of step 4 are stored with the account of the person. The operator could read them.
- The published rankings let others repeat the count. They do not prove that these are the ballots that people cast.
- The receipt can prove how you voted. Somebody could use that to buy or force a vote.
- No outside specialist has checked this design.

### How a legislature makes a law

A **legislature** is the elected group that makes laws. It can have two halves, called **chambers**:

- **The district chamber (Type A)** follows population. Its size is about the cube root of the population of the place. A place with 1,000,000 people gets 100 seats.
- **The panel chamber (Type B)** gives each direct part of the place the same number of seats, large or small. Only a part with five people or fewer can get less. When there are many parts, neighbors share a group of seats, called a panel. The rule is that this chamber is not larger than the first one.

A place with no smaller parts has only the first chamber. A place can also choose to have no panel chamber, if a supermajority of its parts agrees.

1. A member introduces a bill. This is the first reading.
2. The bill goes to a committee, or a vote of the members sends it straight to the full legislature.
3. The committee studies the bill, votes and reports.
4. The second and third readings follow. A reading is a step where the bill is read into the record. The members can vote to skip these two.
5. The full legislature votes. An ordinary bill needs a "yes" from more than half of all serving members.
6. With two chambers, **each chamber must say yes by itself**. If one chamber does not agree, the bill stops.
7. The bill becomes a law with a number. Every version of its text is kept.

The votes of members are public. The ballots of residents are secret. The **Speaker** leads the meetings, is elected by supermajority, and votes on a bill only to break a tie.

### Committees

1. The legislature creates a committee by supermajority.
2. Each member puts the committees in order of preference.
3. The software places the members by a fixed method. Each member gets about the same number of places. If two members want the same place, the one with the larger share of votes in the election gets it.
4. With two chambers, both are present in the same proportion as in the legislature.
5. The members elect the chair by a ranked vote.

### Petitions and referendums

A **petition** is a proposal from residents. A **referendum** is a direct vote of the residents on one question.

1. A resident writes the full text of the proposed law.
2. Residents sign. They can take a signature back until the check.
3. When there are enough signatures, the election board checks them.
4. A court checks that the text agrees with the Constitution. If neither the place nor a larger place around it has a working court, the petition waits. There is no end date for this wait.
5. The question goes on the next ballot of the place. A legislature can also send a question there by supermajority.
6. Residents vote yes or no. Only votes cast are counted. A person who does not vote counts as neither yes nor no. There is no minimum turnout.
7. An ordinary question needs more "yes" than "no" votes. Some questions need a supermajority of the votes. If the question passes, it becomes law. A law that passes by supermajority of the voters has extra protection until the next election.

### The executive

The **executive** carries out the laws.

1. The legislature starts the executive by supermajority. It gives the task to a committee of at least 5 of its members.
2. The legislature can later change this to an elected office. This needs a supermajority, and also the consent of a supermajority of the parts of the place, if it has parts.
3. The elected office is a committee or one person. For one person, the next four candidates become advisers.
4. The executive proposes people to lead each department. The legislature must agree.
5. The executive can give orders. Each order must name what allows it: a law, the founding act of a department, or an emergency power that is in force. An order that touches elections, courts or the work of the legislature is refused.
6. The legislature or a court can end an order.

Some institutions also open by themselves when a place has enough residents. With the starting settings, committees open at 3,500 residents, and the executive and the court at 5,000. A legislature can open one earlier.

### The courts and the challenge of a law

A **court** starts by supermajority of the legislature. The starting form is a court of appointed judges. The parts of the place each name the same number of judges, or a committee names them. The legislature confirms each one.

A case has at least three judges, and always an odd number. A major question about the Constitution goes to the full court. In a criminal case with a jury, the jury is drawn by lot from the residents. The draw can be checked later.

Any resident can challenge a law, with no fee:

1. The resident names the law and says what it contradicts.
2. The court hears the challenge. If no court is working yet, the challenge waits. It is not refused.
3. If the court finds no contradiction, the challenge ends.
4. If it finds one, the court proposes a repair and sets two time limits.
5. The legislature has two choices in that time. It can change the law, or it can overrule the court by supermajority.
6. If the legislature does neither, the court changes or removes the law itself. The older versions stay in the record.

### Organizations and worker seats

Businesses, parties, nonprofits and informal groups are all organizations. No type has special election rights. Any person or organization can support a candidate.

Workers get seats on the board as an organization grows:

1. Below 100 workers there is no fixed worker seat.
2. At 100 workers the workers elect their first seat.
3. The number of worker seats grows with the number of workers.
4. At 2,000 workers the workers have as many seats as the owners.

A place can lower these two numbers. It cannot raise them.

The same rule applies to government departments and public corporations. The owners of an organization can transfer it only when both sides agree. Only a legislature can create a public corporation.

### Emergency powers and their limit

1. A legislature can declare an emergency for two reasons only: a natural disaster or an actual invasion.
2. The declaration needs a supermajority. It names the area, the methods and the end date.
3. It ends after 90 days at most.
4. A renewal needs a new supermajority vote. The new end is at most 90 days after that vote. Nothing renews by itself.
5. A court can review it, limit it or end it.
6. It can never stop elections, voting, petitions, meetings of the legislature or the courts.

### Not proven in real life

The project tests these tools with automatic tests and simulated people. They are not proven in real communities.

## 3. How the systems work

### A node and its parts

One node holds personal, household, organization and community tools. Every node has all of them. You can leave the community part asleep.

```mermaid
flowchart TB
    U[Phone, computer or TV with a web browser] --> W[Web server]
    subgraph Node[Your node]
        W --> A[Statecraft app]
        A --> P[(Database)]
        A --> R[(Fast memory and job list)]
        R --> J[Background worker]
        C[Clock] --> R
        J --> P
        A --> F[Your files]
    end
    Node -. only through approved links .-> O[Other nodes]
```

### The mesh, and joining by request and approval

Linked nodes form a **mesh**. There is no central computer that every node must use. Each node has its own digital key. It signs its messages with that key, so another node can check who sent them.

To connect two nodes:

1. The owner of node A enters the address of node B.
2. Both nodes show the same row of numbers.
3. The two owners compare the numbers, for example by telephone. Each owner confirms.
4. The owner of node A can now ask to join a community or an organization on node B. A person on node A can ask to join a household or to link with one person there.
5. The people who are responsible there approve or refuse. They can also choose to accept every request without a check.
6. Either side can end the link at any time.

```mermaid
sequenceDiagram
    participant A as Node A
    participant B as Node B
    A->>B: Signed request to connect
    Note over A,B: Both owners compare the numbers and confirm
    A->>B: Request to join
    Note over B: The responsible people decide
    B-->>A: Approved or refused
    Note over A,B: Approved: a link exists until one side ends it
```

The code for this is built and has automatic tests. The mesh is not yet proven in everyday use between nodes of different owners.

### What leaves a node and what does not

With no link and no outside account, your personal data stays on your node. These things can leave after a choice by you or the owner:

| What | When | How |
|---|---|---|
| Items you share, such as a calendar or a note | You share the item with a person or a group on another node | Signed, over the approved link |
| Public records of a community | The node has an approved community link | Signed, readable by the other node |
| Private community records, such as memberships and ballots | The node has an approved community link | Closed for the receiving node |
| Backup copies | The owner chooses a second place | Closed with a key that stays on your node |
| Mail, calls, posts and outside services | You or the owner connect them | Through the outside company that you chose |

Three things to know:

- **A community link copies more than public records.** The copies let the community continue if its node is lost. The other node stores private records closed. Its software opens them only when it takes over the community. But that node holds the key, so its operator could open them earlier. This includes the secret ballots. Link a community only to a node that you trust.
- **Some data of an account is never part of these community copies:** the password, the email address and the location points.
- **When a link ends, new copies stop.** You cannot call back what others have already seen.

A permission that lets a linked node or person use your data is written in a **consent record**. It says who gives, who receives, what, for what use and until when. You can end the permission.

A node also uses the internet to download the software, the maps and updates.

### The record that shows a change

Each official act adds one line to the **audit log**. Each line has a digital fingerprint, made from its content and from the fingerprint of the line before it. If somebody changes the content of an old line, the fingerprints no longer match. The operator can start this check on the page "Audit chain". The database also refuses normal attempts to change or delete a line.

The log shows a change. It cannot prevent every change. The fingerprint covers the content of the act. It does not cover the labels beside it, such as the time and the account that acted. A person with full control of the computer could rebuild the whole log. A linked node that has a copy can help to discover this.

### Sign-in and permissions

- You sign in with a password, or with a **passkey**. A passkey uses the lock of your phone or computer.
- You can add a second step: a code from an app on your phone. It is optional.
- After too many wrong tries, the node makes the person wait.
- Civic roles are not a list that somebody edits. The software works out each role from the facts at that moment. When a term ends, the powers end too.
- A role controls acts. Many community pages are open for everybody to read.
- The **operator** is the person who runs the node. An operator has no extra vote. But the operator controls the computer, so you must trust this person.

### The assistant

The assistant answers questions and helps with tasks, by text or by voice. It has these limits:

1. It can never do more than you may do. The software checks this again at each action.
2. You choose what it may read and write. You can switch each tool off. A tool is one thing the assistant can do, such as adding a task.
3. Small changes that you can undo may happen at once. For important acts, such as sending a message or filing a form, it shows you a card first, or reads it to you. Nothing happens until you approve.
4. It can carry your vote to the ballot. You see your choices and approve them. The choices are not kept in the conversation.

For free conversation the assistant needs an AI model. Without a model it understands only fixed phrases. The model can run on your own computers, or you can use the service of a company with your own account. If you use a company, your words and the data needed for the answer go to that company.

### Where data is kept and how it is backed up

Data is in a database (PostgreSQL) and in file folders on the node. You can download your own data and close your account on the page "My data". Your public acts stay in the public record after you close it.

The starting plan for backups:

- The data of people and the chat messages: every hour.
- The files: every night.
- The whole database: only when the owner turns it on.

Each backup is closed with a key. A test each month checks that the backups can be opened and restored. At first, all backups are on the same computer. **Add a second place**, for example an external drive, another node or online storage. Keep the key in a different safe place. Without the key, nobody can open the backup.

### Updates

The node does not install an update by itself. The owner opens the update page, checks for a new version and starts the update. Running the start command again also updates the node. The page keeps a history and can go back to the earlier version. On some installs the page needs a helper program on the computer.

### The containers

Each program runs in its own closed space, called a **container**. The free program Docker manages them. The full install has these:

| Container | What it does |
|---|---|
| `nginx` | The web server. It receives each request from your browser. |
| `app` | The Statecraft program (PHP and Laravel). |
| `postgres` | The database, with support for maps (PostGIS). |
| `redis` | Fast memory for things that can be made again. |
| `redis_queue` | The list of jobs that wait. |
| `horizon` | The workers that do those jobs. |
| `scheduler` | The clock. Each minute it checks what is due, such as an election step. |
| `etl` | The program that loads maps and population numbers. |

Other containers are off until the owner turns them on:

- **Chat and calls:** `matrix`, `mas`, `livekit`.
- **Outside chats:** four `bridge-` containers. Each needs your account at that service.
- **Live video:** `mediamtx`, `stream_ingress`. You need an account at an outside company only to show the video there.
- **Telephone:** `phone_stream`, `livekit_sip`. They need an account at a telephone company.
- **Reach the node from outside:** `tunnel`, `tlsproxy`, `names`, `mail`. They need a domain name, which is an address such as example.org.
- **Private connections between nodes:** `relay`, `relay-pass`, `meeting`, `private-net`, `private-net-pass`, `entry-pass`, `entry-way`. They need another node.
- **Shared folders at home and signed documents:** `folders`, `signing`.
- **A tool for developers only:** `vite`.

Parts that need an outside account or a second node were not all tried in real life.

### The light and the full install

- **The full install** runs every main container and can run communities. It always holds the map data. Missing map files download in the background.
- **The light install** is for a small computer, such as a Raspberry Pi with 1 GB of memory. It runs six containers: web server, app, database, one fast memory, one worker and the clock. It gives you the personal and household tools. The community part is present but asleep, and its election clocks are stopped. It also holds the map data, but you can leave the map data out.

On the first start, the install script measures the memory and chooses one. You can also choose yourself. The steps are in [INSTALL.md](INSTALL.md).

## For developers

The code is the authority. If this page and the code disagree, the code is right. Good places to start:

- The one door for official acts: [`ConstitutionalEngine.php`](../app/Domain/Engine/ConstitutionalEngine.php)
- The fixed rules and the limits of settings: [`ConstitutionalValidator.php`](../app/Services/ConstitutionalValidator.php)
- The threshold of each vote: [`vote_types.php`](../config/constitution/vote_types.php)
- The count: [`VoteCountingService.php`](../app/Services/VoteCountingService.php)
- What a community link copies: [`mesh_copy.php`](../config/cga/mesh_copy.php)
- The assistant's permission check: [`AssistantAccess.php`](../app/Services/Assistant/AssistantAccess.php)
- The containers: [`docker-compose.yml`](../docker-compose.yml) and [`docker-compose.light.yml`](../docker-compose.light.yml)

All documents are listed in [docs/README.md](README.md).
