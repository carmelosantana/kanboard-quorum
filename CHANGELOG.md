# Changelog

## 0.2.0 — Unreleased

- Agents can read, create, answer, edit, schedule, cancel and reopen polls over MCP with `quorum_read` and
  `quorum_write`. Needs McpServer 0.7.0.
- A second request that repeats installation now skips existing tables and indexes.

## 0.1.0 — 2026-12-13

- Offer up to twelve times to a project and collect yes, maybe or no from everyone in it, one tap per time.
- Show each person's answer, the best time so far and who has not answered, in each reader's time zone.
- Schedule a time to create one dated task; reopen and reschedule to move the same task, reopen it if it was closed
  and refresh Quorum's lines in its description.
- Edit, withdraw a time with Undo, cancel and delete polls.
- Find polls from the Switchboard palette and read them through a personal Kanboard API token.
