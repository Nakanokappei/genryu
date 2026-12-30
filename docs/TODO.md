# TODO

Things decided but not built yet, with the condition they wait for. The
principle behind the human-facing ones: human on the loop, not in the
loop — nothing waits for a person, a person looks after the fact.

## Waiting for a decision

- **Headlines overclaim since hedges were banned** (found 2026-09-26,
  noted 2026-12-30). The headline layer and `ScoreHeadline` (the must
  `unhedged`, counted by `App\Support\Hedges`) forbid may / might /
  可能性 and the like. Rewriting five articles locally to compare, all
  five headlines had passed before and four of the five failed after
  (three attempts each), mostly on `faithful`: a result from a test
  furnace was stated as done in industry, one in human cells as done in
  plants. The leads, changed at the same time, improved. The proposal:
  keep the check in code, and change the examples in the headline prompt
  (they overclaim themselves) so that a headline narrows its claim to
  what the material vouches for and then states it flatly, naming the
  scope (in a test furnace, in human cells) when it needs one. Then
  rewrite the same five (documents 4, 11, 21, 107, 117) locally and
  compare. First check whether the headline prompt in production has
  changed since 2026-09-26, and how often its headlines fail `faithful`.

## After the production deployment

- **A daily mail that asks for a human look** (decided 2026-09-22). The
  screening runs without anyone reviewing (a 要確認 gets one second pass
  by the next model up and is decided); still, once a day, one mail
  should point a person at what deserves a look: documents adopted or
  rejected that day (counts and titles, the second-pass ones marked),
  screenings that failed, sources whose fetch failed or whose bodies came
  out short (本文が短い), and the cache / cost figures. Waits for the
  production environment, because no mail can be sent from here yet.
  Likely shape: a scheduled command (`schedule:run`) rendering one
  Markdown mail through the framework's mailer; no per-event mails.

## If the PoC calls for it

- **Background from outside the model** (Wikipedia EN with pinned
  revisions, as ChatGPT's dossier design describes). Cut on 2026-09-23:
  the PoC asks whether the model's own general knowledge is enough, so
  `knowledge` items are marked and can be judged first. Build this only
  if those items prove wrong often enough to matter.

## When human decisions start to accumulate

- **Human decisions as few-shot examples for the screening** (idea
  2026-09-22). A person's verdict on a document (adopt / reject, with a
  line of reason) is worth more than any prompt text: keep it on the
  document, and give the screening the verdicts on earlier documents of
  the same source as examples. Since the prompt is cached as one block,
  the examples go after the cache breakpoint, before the document, so the
  fixed prompt stays cached and only the examples vary per source.
  The verdict is recorded on the document screen since 2026-09-22
  (人の判定, `documents.human_decision`); the daily mail above is where a
  person would come from.
- **Then, examples chosen by similarity** (same idea): embed the
  documents (title + first part of the body) and, for a document to
  screen, pick the few human-decided documents nearest to it — across
  sources, not only its own — instead of the latest ones of the source.
  Needs an embedding column (pgvector) and one embedding call per
  document at fetch time.

- **Run the scheduler in production** (2026-09-25): `media:prune-images`
  is scheduled daily in `routes/console.php` to delete the top images
  drawn more than 30 days ago, but nothing runs the scheduler locally.
  In production, run `php artisan schedule:run` every minute (cron or the
  platform's scheduler). Until then it can be run by hand.

## Waiting for a decision

Found on 2026-09-27 while the first benchmarks (ベンチマーク) were read;
the proposals below are not decided.

- **One odd page rewrites a source's document settings.** When the saved
  settings (文書の設定) find no body on a page, `FetchDocument::markdown`
  has the agent propose new ones and saves them to the source, so every
  later document is read with settings made for that page. IEEE
  Spectrum's feed carries sponsored pages on other sites, and one of them
  replaced the settings its articles need. It can happen to any source,
  not only a benchmark. Proposal: when a source already has settings,
  fail that document and leave the settings alone. To weigh: a site that
  is redesigned would then need a person to set them again, which the
  proposal on a miss was there to avoid.
- **Links to other sites in a benchmark's list.** The sponsored pages
  above (three Wiley papers and a webinar) are embedded as if they were
  IEEE Spectrum's articles, and nothing in their titles lets the title
  filter catch them. Proposal: do not fetch a benchmark's document whose
  host is not the benchmark's own. Check first what the links to other
  hosts are on TechNews (14) and Ny Teknik (3): a subdomain of the same
  site should still be read.
