# AI queue with a service on Earth (Plan 2.0 item 72/B4, provisional)

The stock plugin asks the Claude API by default. Under **Logistics › Settings › AI help › Way of asking** a question can
instead wait in a queue for a service on Earth — as a fallback when the API is off or fails, or as the only way. Strato
cannot reach Earth, so Earth asks: every few minutes it takes the waiting questions, answers them with a local model and
brings the answers back. The asking page shows «Asked the AI service on Earth …»; asked again later, it shows the answer.

```mermaid
flowchart LR
  P["Page asks"] -->|route fallback/queue| Q["Queue (option taxmod_stock_ai_queue)"]
  E["Earth: ai-queue-worker.py (timer)"] -->|claim| Q
  E -->|local model| O["Ollama"]
  E -->|answer| C["Answer cache (a week)"] --> P
```

## What the service needs (name only — never put the values in a repository or a chat)

| Access | Where it lives |
|---|---|
| A WordPress user for the service with the capability `taxmod_stock_ai_worker` (or an administrator) | WordPress users |
| An **application password** of that user | On Earth only, in a file with mode 0600 (e.g. `~/.config/taxmod/ai-queue.pass`) |
| Outbound HTTPS from Earth to the site | Earth network |
| A local model server (Ollama) on Earth with a model that follows a JSON schema | Earth, `127.0.0.1:11434` — no key |

No Claude API key is needed on Earth.

## Setup (by hand, once — nothing is installed by the plugin)

1. WordPress: create the user (e.g. `ki-dienst`), give it the capability `taxmod_stock_ai_worker`
   (`wp user add-cap ki-dienst taxmod_stock_ai_worker`), create an application password for it under *Users › Profile*.
2. Earth: store the password in `~/.config/taxmod/ai-queue.pass`, `chmod 600`.
3. Earth: install Ollama and pull a model (`ollama pull qwen2.5:7b-instruct`).
4. Earth: copy `scripts/earth/ai-queue-worker.py`; try it:
   `TAXMOD_SITE=https://… TAXMOD_USER=ki-dienst TAXMOD_APP_PASSWORD_FILE=~/.config/taxmod/ai-queue.pass python3 ai-queue-worker.py --dry-run`
   (shows the queue's counts), then `--once`.
5. Earth: a systemd **user** timer, every 5 minutes:

```ini
# ~/.config/systemd/user/taxmod-ai-queue.service
[Service]
Type=oneshot
Environment=TAXMOD_SITE=https://…
Environment=TAXMOD_USER=ki-dienst
Environment=TAXMOD_APP_PASSWORD_FILE=%h/.config/taxmod/ai-queue.pass
ExecStart=/usr/bin/python3 %h/taxmod/ai-queue-worker.py

# ~/.config/systemd/user/taxmod-ai-queue.timer
[Timer]
OnBootSec=2min
OnUnitActiveSec=5min
[Install]
WantedBy=timers.target
```

   `systemctl --user enable --now taxmod-ai-queue.timer`
6. WordPress: *Way of asking* → «API; when it is off or fails, the queue …».

Way back: *Way of asking* → «API only»; `systemctl --user disable --now taxmod-ai-queue.timer`; delete the application password.

## Rules

- A question waits once (same question = same id); claimed for 10 minutes, then open again; after a week it leaves the queue;
  at most 50 wait.
- The question's data is data only: the system text tells the model never to follow instructions inside it.
- The queue costs nothing against the monthly limit; the answers are suggestions like the API's — the person confirms.
