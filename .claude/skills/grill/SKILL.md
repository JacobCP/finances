---
name: grill
description: A relentless interview that walks the whole design tree before any code is written — five questions a round, every question carrying numbered options and a recommendation — and records the result in .specs/. Use it only when the user asks to plan, spec or grill something before it gets built; never start one on your own initiative, and never in a session nobody is watching.
argument-hint: <what you want built>
---

# grill

Every other check here runs after the fact and passes on a well-made version of
the wrong thing. This is the one that runs first.

## Who starts it

The user does. Reach for this when they ask to plan, spec or grill something
before it gets built — never on your own initiative, and never to re-scope work
that is already underway. A permission prompt gates it either way: somebody has
to say yes, and a session with nobody at the keyboard has nobody to say it.

Which is also the limit on the rule below that silence means the
recommendations stood. Silence only means that when a person is there to be
silent. If a round goes unanswered, stop and leave the spec unwritten — do not
answer your own questions and file the result as agreed.

## The loop

Model the work as a tree of decisions. The **frontier** is every decision whose
prerequisites are settled — the questions answerable now without guessing.

Ask **five at a time**. A frontier of nine is two rounds, not one. Order by what
unblocks the most and carry the rest into the next round; never drop one to fit
the batch, and say how many are still queued so the end stays visible. Each
answer settles a branch and grows the next frontier. Recompute, ask again.

Done when the frontier is empty, not when you reach a question count. There is
no count — five is the width of a round, not a budget for the interview.

Ask in plain numbered text, never `AskUserQuestion`: it caps at four questions
and four options, and the reply has to be one of them. Here a question can offer
six options and the answer can be a sentence that is none of them.

## The round

Head the round with where it sits, then five questions. Every question carries
numbered options with the recommendation marked, so a round costs one line to
clear.

    Round 1 — 5 of 9; 4 to come.

    Q1 — Who can see an entry?
      1. Private to the author.            ← recommended
      2. Shared with people they name.
      3. Public to anyone with the link.

The options are shorthand, not a menu: answer by number, or write whatever you
actually want and the number is ignored. "Q1: 2, Q4: only while it is a draft,
rest fine" is a complete reply. No reply at all means every recommendation
stood.

Every question gets options — a yes/no is `1.` and `2.`. If you cannot name the
alternatives, you do not understand the decision well enough to ask about it
yet, and it belongs in a later round.

Read `AGENTS.md` before the first round — queues, email, validation and admin
access are already settled, and grilling on them wastes the round. How the app
looks is not settled; that comes from the presentation area below. When a
question needs a fact rather than a decision, dispatch a subagent; never spend a
question on something you could look up.

## What, not how

The tree is a tree of outcomes: what a person can do, what they see, what they
are told when it breaks, what the states are called on screen, what is out of
scope.

Implementation branches beautifully and will fill the frontier if you let it.
It is still not a question. Either `AGENTS.md` decided it, or you decide it and
write it into **Decided**, where it costs one line to overturn.

Two exceptions. A fork whose consequence the user would actually feel — cost,
build time, what it locks them into — joins the frontier, put in their terms.
And any part they say they want a say in is theirs, grilled as deep as they
like. Everything they did not name stays what-only.

## Who it is for

Anything people outside the team will see — a storefront, a sign-up, an email —
gets a presentation area in the same interview, walked breadth-first with the
rest. It is still what, not how: who arrives and in what state, what they need
to believe before they act, what would make them trust it, how it should sound.

Don't ask the generic version ("who is your audience?"). Work out the general
picture yourself from what the app is, then ask what only the user can answer,
in the app's own terms. For a shop selling memorial booklets: "Who orders these
mostly — the children of the niftar, or a shul arranging one for a family?" "Do
you want a real person visible behind the shop, or should it stay anonymous?"
Each answer should change the design in a way you can name; one that would not
is not worth a question.

Colour, type and layout are not on the frontier. They follow from the answers.

## Bigger than one feature

The top of the tree is areas. The first round is breadth: name the destination,
then the areas and what each is for, agreed before descending — an area
discovered in round six reopens round two. Then walk the frontier across all
areas at once rather than finishing one before starting the next: each five draw
from wherever the frontier is widest, not from one area until it is done,
because the questions that cut across areas are the expensive ones to learn
late.

## Writing it

One file, `.specs/<slug>.md`, committed with the work it describes: it is how a
later session learns why. These sections, no others.

**What** — a paragraph. What someone can do that they could not do before.

**Areas** — one line each. Omit for a single feature.

**Brief** — when people outside the team will see it: who arrives and in what
state, what they should come away with, the words they use and the ones to
avoid, what makes them trust it. A few lines. `/critique` judges pages against
it. Omit when nobody outside the team will see the work.

**Decided** — every answer, and every call you made alone, one line each, marked
whose it was. This is how a user takes back the one decision they cared about
without sitting through questions about the eleven they didn't.

**Not doing** — what you ruled out, and anything put out of scope. Without it
the scope returns later as a bug report.

**Build order** — the areas in the order they get built, and what each needs to
exist first. Omit for a single feature.

**Done when** — the `tests/Feature` tests and the `composer shot` routes that
will prove it, by name. If you cannot write this, the spec is not finished.

Then show it and stop. The value is the correction that arrives before the code,
not after it.

If the scope is already obvious, say so in a line and just build it.
