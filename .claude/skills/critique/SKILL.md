---
name: critique
description: A fresh pair of eyes on pages that customers or the public see — screenshots judged against the brief by an agent that did not build them, as the person arriving would. Use when such a page is new or substantially changed, before reporting back; not for small tweaks or internal screens.
---

# critique

`composer shot` proves a page renders. It cannot tell you whether the page
works on the person it is for, and neither can the agent that built it: that
agent knows the spec, so it reads the copy as the spec read back and finds
nothing missing. This hands the pages to somebody who knows only who they are
for.

## Run it

1. Shoot every page in the change that people outside the team see, full
   height, at both widths — `composer shot -- --guest --full / /pricing`, and
   without `--guest` for a signed-in customer's pages. A full-page shot much
   taller than a screen is shrunk until its text is unreadable when you open
   it, so cut it into screen-high pieces first.
2. Find the Brief in `.specs/`. If there is none, say so in the report, and let
   the reviewer work from what the pages themselves say the app is.
3. Give the pieces and the Brief — not the rest of the spec, not the code — to
   a fresh agent, with the strongest reference shots when judging a design
   direction. Add the facts a screenshot cannot show it, or it will be
   confidently wrong about them: the owner's standing rules (no people in
   photos, say), what is live or real, and that text in a script it reads
   poorly has been checked. Then this:

   > You are the person the Brief says arrives here, seeing this for the first
   > time. Look at every screenshot and answer plainly. What is this, and who is
   > it for? What would make you go ahead, and what would make you leave? What
   > does each page want you to do, and is that the loudest thing on it? Which
   > words read as written for whoever built it rather than for you —
   > explanations of how it works inside, instructions meant for the owner,
   > rules defended before anyone asked? What would you need before trusting
   > it? Where does it fall short of the Brief? Name the page and the place for
   > each.

## Then

Judge what comes back; a wrong finding is worth a sentence saying why, not a
fix. Fix what is clearly wrong, shoot again, and report everything: what you
fixed, so the user can check it, and the judgment calls that are theirs, each
put as a question. Nothing gets fixed without being listed.
