---
id: llm/skills
section: llm
slug: skills
title: Adding Tools
summary: How a console command becomes a tool an agent may call through `#[AsTool]`, MCP hints, and registry discovery.
order: 30
locale: en
status: canonical
verified_against: 2026.12.09.0110
keywords:
  - "#[AsTool]"
  - "#[AsCommand]"
  - readOnly / destructive / idempotent
  - "env::AI_ENABLE_*"
---
# Adding Tools

A Semitexa tool is just a normal console command that also carries core's `#[AsTool]` metadata. That second attribute is what makes the command discoverable and governable for the assistant, and for any agent that speaks the Model Context Protocol.

## How it works

You add `#[AsTool]` to a real command class, say honestly whether it is read-only, destructive or idempotent (the defaults assume the worst), choose the confirmation and the arguments an agent may set, and optionally gate the tool through `.env` with `allowed: 'env::VAR::false'` when it should not always be exposed. A tool appears only on the surfaces it names, and the default is `['console']`: to offer it to an MCP client as well, add `mcp`, for example `surfaces: ['console', 'mcp']`. The `mcp` surface is served over HTTP by `POST /mcp`, and that endpoint runs only tools written as a `ToolInterface` class; a console command marked `mcp` is not served by any MCP transport yet. (The coding-agent server of `semitexa/mcp-dev`, `bin/semitexa mcp:serve`, runs its own fixed list of development commands, not the `mcp` surface.) See [Serving tools over HTTP](skill-contract.md#serving-tools-over-http-post-mcp). See [Surfaces](skill-contract.md#surfaces-where-a-tool-appears). `bin/semitexa ai:tools --json` lists every tool with its surfaces.

## Why this matters

This keeps AI operations grounded in the same command system humans already use. Teams do not need a second hidden automation layer just for agents.
