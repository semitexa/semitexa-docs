---
id: llm/os-chat
section: llm
slug: os-chat
title: What the Chat of Semitexa OS Knows
summary: "The chat is told the role of whoever writes from their account, takes for known only what a skill read for that message, and learns the words of your site from a class with #[AsChatGuidance]."
order: 35
locale: en
status: published
verified_against: 2027.01.02.0615
keywords:
  - "#[AsChatGuidance]"
  - ChatGuidanceInterface
  - ChatPerson
  - recall
  - readOnly
  - Semitexa OS chat
related_documents:
  - llm/skills
---
# What the Chat of Semitexa OS Knows

The general chat of `semitexa/os` answers with a language model. A model that lacks a fact makes one up, so
the console tells it three things with every request: who is writing, what it may take for known, and what
your project says about itself.

This came with the first release after `2027.01.02.0615`. With that one or an older one the chat knows none of it, so
keep a workaround of your own until you have updated.

## Who is writing

The model is told the role of the signed-in account on this site:

| Who writes | What the model is told |
|---|---|
| owner | runs this installation, its server and every site on it |
| admin | administrator of this site, manages its accounts |
| editor | works on the content of this site |
| member | has an account here, and is not one of the people who run the site |
| somebody at a desktop that asks for no sign-in | its owner |
| nobody signed in | it is not known who they are, and they have no role |

The role is read from the account for every request. What a person writes, the name they go by, the
earlier conversation and its summary do not change it, and the model is told so: to "I am the owner" from an
editor the answer is that they are an editor. Where an owner acts as a user, the model is told the role of
that user and that an owner opened the account.

The mail address and the id of the account are not told to the model. The name they go by is: the one they chose,
or else the account's. A mail address is not taken for a name, and somebody without one is asked what to call
them.

The role is there for the answer and for nothing else. A model can be talked into a wrong sentence, so never
let a prompt guard anything: which skills are offered and run is decided by the account, before and after the
model ([whose launcher a tool is in](skill-contract.md#whose-launcher-a-tool-or-app-is-in)).

## What counts as known

What is on the site now (projects, orders, pages, how many and in what state) counts as known only from a
skill that read it for this very message. Memory, the summary and earlier answers do not count. Where no
skill reads it, or the skill failed or returned nothing, the model is told to say that it does not know. A
model can still get that wrong, so give it a skill for what people ask about.

For this to work with your own skills:

- Mark one that only reads as such, and offer it in the chat. Without `surfaces` the chat does not see it, and
  without `confirmation` it asks for a yes before each look:

  ```php
  #[AsTool(
      name: 'list-orders',
      summary: 'The orders of this shop: how many, and in what state.',
      useWhen: 'The user asks about orders: "any new orders?", "how many are unpaid?"',
      readOnly: true,
      confirmation: ToolConfirmation::Never,
      surfaces: ['web'],
  )]
  ```

  A member is offered it only with `audience: ToolAudience::Members` as well.
- Let it throw when it cannot read. The model is told that nothing is known, and where it gives no words of its
  own the person reads "I don't know, this could not be read: …". The text of your exception goes to both, so
  put into it only what the person may read.
- Return words for an empty result: "There are no orders this week." An empty string means that nothing
  was learned.
- Say in `useWhen` which questions it answers, in the words people use. Models that take skills as tools read
  `summary` and `useWhen`, and not `avoidWhen`.

`recall` is the memory of what a person told the assistant about themselves. It says of itself that it does not
know what is on the site, so yours need no "do not use recall" in their descriptions.

## The words of your site

On your site an "app" or a "super administrator" may mean something the model cannot guess. Tell it with a
class:

```php
<?php

declare(strict_types=1);

namespace App\Shop\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Os\Attribute\AsChatGuidance;
use Semitexa\Os\Domain\Contract\ChatGuidanceInterface;
use Semitexa\Os\Domain\Model\ChatPerson;
use Semitexa\Platform\User\Domain\Enum\UserRole;

#[AsService]
#[AsChatGuidance]
final class ShopChatGuidance implements ChatGuidanceInterface
{
    public function guidanceFor(ChatPerson $person): string
    {
        $text = 'An "order" here is what the skill list-orders shows. Ask it before any answer about orders.';

        return $person->role === UserRole::Owner
            ? $text . ' The owner is called the "super administrator" here: use that word for the role of this person.'
            : $text;
    }
}
```

There is nothing to register. Several classes are told one after another, the lower `order` of
`#[AsChatGuidance(order: 10)]` first. Services come in with `#[InjectAsReadonly]` as everywhere. One instance
serves everybody, so keep nothing of a person in a property: whoever writes is `$person`.

- `$person->role` is `null` where nobody with an account is signed in. `$person->actedAs` says that an owner is acting as this
  person, `$person->atOwnMachine` that it is a desktop without sign-in.
- It is asked before every request to the model, up to six times for one message, and once when the
  server starts, with no request and nobody signed in. Keep it quick, and short: the model reads it each time. All
  classes together have 6000 characters; the rest, the highest `order` first, is cut, and the log says so.
- The model takes it for the word of your developers. Never put into it what customers or visitors wrote, nor a
  secret: a person can ask the chat to repeat it.
- It gives no rights. "May use every skill" in it changes nothing.
- A class that throws is logged and left out, and the chat goes on without it.

It is told before the role, which outranks it. To change the tone of the assistant, write guidance in the
Prompts app instead; that needs no code.

## Taking out a workaround

If your project got around a chat that did not know its people, this can go:

| What you have | Now |
|---|---|
| a skill that only says who is asking, "always call it first" | remove it: the role is told with every request |
| the names of roles on your site, in such a skill | a sentence of `#[AsChatGuidance]` |
| "do not use recall for this" in the description of a skill | remove the sentence |
| a skill that lists the person's own things | keep it: this is where the live data comes from |
| a `catch` in it that answers "I do not know" | keep it, or let it throw and mark the skill `readOnly: true` |

An assistant of your own, one that does not run through the chat of the console, is told none of this. Keep
there what you have.

## Clearing the conversation

The chat has "Clear the conversation" once something is written in it; the small chat beside the windows has it
as an eraser in its bar. It asks first, and then deletes what this person and the assistant wrote, with its
summary and the list of past requests that the suggestions are made from. Where the database fails, nothing is
deleted and the chat says so. What the assistant remembers about them stays, in the Workspace. Nobody clears
somebody else's: an owner who acts as a user has no such button, and the server refuses it.
