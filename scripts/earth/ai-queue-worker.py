#!/usr/bin/env python3
"""Plan 2.0 item 72/B4 (provisional): the AI queue service on Earth.

Strato cannot reach Earth, so Earth asks: this script takes the waiting AI questions from the stock plugin's ability
taxmod-stock/ai-queue, answers each with a local model (Ollama, JSON-schema output) and brings the answer back. One run
handles what waits and ends; a systemd timer (see docs/ai-queue-earth.md) runs it every few minutes.

Settings come from the environment only, never from this file:
  TAXMOD_SITE              https://example.org (the WordPress site)
  TAXMOD_USER              the WordPress user of the service
  TAXMOD_APP_PASSWORD_FILE file holding that user's application password (mode 0600)
  OLLAMA_URL               default http://127.0.0.1:11434
  OLLAMA_MODEL             default qwen2.5:7b-instruct (any model that follows a JSON schema)

  python3 ai-queue-worker.py [--once] [--max N] [--dry-run]
"""

import argparse
import base64
import json
import os
import sys
import urllib.error
import urllib.request

ABILITY = "/wp-json/wp-abilities/v1/abilities/taxmod-stock/ai-queue/run"


def site_call(action: dict) -> dict:
    site = os.environ["TAXMOD_SITE"].rstrip("/")
    with open(os.environ["TAXMOD_APP_PASSWORD_FILE"], encoding="utf-8") as handle:
        secret = handle.read().strip()
    token = base64.b64encode(f"{os.environ['TAXMOD_USER']}:{secret}".encode()).decode()
    request = urllib.request.Request(
        site + ABILITY,
        data=json.dumps({"input": action}).encode(),
        headers={"Content-Type": "application/json", "Authorization": "Basic " + token, "User-Agent": "taxmod-ai-queue-worker"},
        method="POST",
    )
    with urllib.request.urlopen(request, timeout=60) as response:
        return json.loads(response.read().decode())


def ask_model(job: dict) -> dict:
    url = os.environ.get("OLLAMA_URL", "http://127.0.0.1:11434").rstrip("/") + "/api/chat"
    body = {
        "model": os.environ.get("OLLAMA_MODEL", "qwen2.5:7b-instruct"),
        "stream": False,
        "format": job.get("schema") or "json",
        "options": {"temperature": 0},
        "messages": [{"role": "system", "content": job["system"]}, {"role": "user", "content": job["data"]}],
    }
    request = urllib.request.Request(url, data=json.dumps(body).encode(), headers={"Content-Type": "application/json"}, method="POST")
    with urllib.request.urlopen(request, timeout=300) as response:
        reply = json.loads(response.read().decode())
    answer = json.loads(reply["message"]["content"])
    if not isinstance(answer, dict):
        raise ValueError("the model did not answer with an object")
    return answer


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--once", action="store_true", help="one claim only, then end")
    parser.add_argument("--max", type=int, default=3, help="questions per claim (1-10)")
    parser.add_argument("--dry-run", action="store_true", help="only show the queue's counts")
    args = parser.parse_args()

    if args.dry_run:
        print(json.dumps(site_call({"action": "status"})))
        return 0

    handled = 0
    while True:
        jobs = site_call({"action": "claim", "max": max(1, min(10, args.max))}).get("jobs", [])
        for job in jobs:
            try:
                site_call({"action": "answer", "id": job["id"], "answer": ask_model(job)})
                handled += 1
            except (urllib.error.URLError, ValueError, KeyError, json.JSONDecodeError) as error:
                site_call({"action": "fail", "id": job["id"], "error": str(error)[:300]})
                print(f"failed {job['id']}: {error}", file=sys.stderr)
        if args.once or not jobs:
            break
    print(f"answered {handled}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
