---
id: llm/overview
section: llm
slug: overview
title: LLM Module Overview
summary: What `semitexa/llm` adds to the framework and how your project can expose its own commands to the assistant as tools.
order: 10
locale: en
status: canonical
verified_against: 2026.12.09.0110
keywords:
  - "#[AsTool]"
  - custom tools
  - SkillManifest
  - policy-aware execution
related_documents:
  - prompt/overview
---
# LLM Module Overview

The `semitexa/llm` package gives a Semitexa project a governed AI surface: your own console commands can become discoverable tools instead of living behind ad-hoc prompt instructions.

## How it works

You keep writing normal console commands. When one should be usable by the assistant, you add core's `#[AsTool]` next to `#[AsCommand]`, say what it does with the Model Context Protocol's hints (`readOnly`, `destructive`, `idempotent`), choose its confirmation and exposed arguments, and let the manifest expose it to the LLM layer. A window the shell opens is declared with `#[AsApp]` instead. `#[AsAiSkill]` still works as a deprecated shim.

## Why this matters

This keeps AI integration inside the framework contract. Teams extend the system by adding real commands and explicit metadata, not by teaching a model private tribal knowledge about the project.
