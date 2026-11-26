# Laravel + MariaDB Vector

A small reference application: markdown files in, semantic search out, with the
embeddings and the application data living in the same MariaDB database.

Everything here uses what Laravel 13 and `laravel/ai` already provide. There is no
custom SQL, no glue package, and no vector service to run alongside the database.

A step-by-step tutorial for this app is on mariadb.org:
[Build an "ask the docs" app with Laravel 13 and MariaDB Vector](https://mariadb.org/build-an-ask-the-docs-app-with-laravel-13-and-mariadb-vector/).

## What it does

`php artisan ingest` splits the markdown files in `content/` into chunks, turns
each chunk into a 1536-dimension embedding through the Laravel AI SDK, and stores
it in a MariaDB `VECTOR` column with an HNSW index.

`php artisan ask "..."` embeds the question, finds the closest chunks with
`whereVectorSimilarTo`, prints the cosine distance of each match, and hands them to
an agent to answer from.

## Requirements

- PHP 8.3+, MariaDB 11.7 or later (11.8 LTS or 12.3 LTS recommended)
- An OpenAI API key, or any other embedding provider the AI SDK supports

## Setup

```bash
composer install
cp .env.example .env && php artisan key:generate

docker compose up -d          # MariaDB 12.3 on port 3308
php artisan migrate
php artisan ingest
php artisan ask "why should I not use the mysql driver with MariaDB?"
```

The compose file publishes MariaDB on **3308**, not 3306, so a MySQL you already
run locally keeps working.

Set your key in `.env`:

```dotenv
OPENAI_API_KEY=sk-...
```

## HTTP endpoint

The same retrieval is available over HTTP:

```bash
php artisan serve
curl -s -X POST localhost:8000/api/ask \
  -H 'Content-Type: application/json' \
  -d '{"question":"why should I not use the mysql driver with MariaDB?"}'
```

It returns `{"answer": "...", "sources": [{"source": "...", "distance": 0.329}]}`,
`422` if `question` is missing, and `404` if nothing in the ingested documents is
similar enough. The route is throttled to 10 requests per minute because every call
spends embedding and chat tokens.

## The database side

```php
Schema::create('documents', function (Blueprint $table) {
    $table->id();
    $table->text('content');
    $table->vector('embedding', 1536);
    $table->vectorIndex('embedding');
});
```

`vectorIndex()` emits `vector index ... M=6 DISTANCE=cosine`. Three rules follow
from that, and all three are easy to trip over:

- the indexed column must be `NOT NULL` — do not add `->nullable()`
- a table may have only one vector index
- the index is only used when the query's distance function matches its `DISTANCE`

On the model, the `AsVector` cast does the encoding both ways:

```php
protected function casts(): array
{
    return ['embedding' => AsVector::class];
}
```

## Local embeddings with Ollama

The embeddings can come from a local model instead of OpenAI, so the text of your
documents never leaves your machine during ingestion. Only the embeddings become
local: the agent that writes the answer still uses the chat provider from
`config/ai.php`. Tested with `nomic-embed-text` (768 dimensions) on MariaDB 12.3:

```bash
brew install ollama && brew services start ollama
ollama pull nomic-embed-text
php artisan vendor:publish --tag=ai-config
```

1. In `config/ai.php`, set `'default_for_embeddings' => 'ollama'`.
2. In the migration, change `vector('embedding', 1536)` to `vector('embedding', 768)`.
3. Rebuild and re-ingest: `php artisan migrate:fresh && php artisan ingest`.
4. Raise the cut-off: distances are not on the same scale from one model to another.
   With `nomic-embed-text`, relevant passages sit at 0.23 to 0.38 but an unrelated
   question still matches at 0.64 to 0.66, so the default `0.25` never returns a
   404. Use `--similarity=0.45` with `ask`, or raise the default in
   `Document::search()`.

A table must hold the vectors of one model only: if you switch models, re-ingest.
Set `OLLAMA_URL` in `.env` if Ollama runs on another machine.

## Benchmarks

A few optional Artisan commands measure how MariaDB Vector behaves on real embeddings, and compare
it with pgvector on the same vectors. They are measuring tools for one machine and one client, not a
verdict on either database. They need Ollama (no API key) and Docker.

```bash
# MariaDB 12.3 on port 3309, PostgreSQL 17 + pgvector on port 5433 (throw-away data)
docker compose -f docker-compose.bench.yml up -d
# If Docker Hub refuses the pgvector image, build it locally:
docker build -f Dockerfile.pgvector -t pgvector/pgvector:pg17 .
```

The pgvector runs need the `pdo_pgsql` PHP extension.

1. **Embed once.** Chunks the text files of one or more folders (about 600 characters each), embeds
   them with Ollama and stores the vectors in `storage/app/bench` (git-ignored). Every later run of
   every engine uses the very same vectors. Re-run the same command to resume.

   ```bash
   php artisan bench:embed ~/some/docs ~/some/code --ext=md,php --max=50000 --queries=100
   ```

2. **Index build, speed and quality.** Loads the vectors, builds the index before or after the load,
   and reports build time, latency (avg, p50, p95, p99), recall@10 against exact neighbours computed in
   PHP, and whether `EXPLAIN` shows the index. `--shape=binary` sends the MariaDB query vector as a
   binary literal instead of `vec_fromtext(?)`.

   ```bash
   php artisan bench:run --rows=50000 --m=6,16 --ef=20,40,100,500 --shape=laravel,binary --mhnsw-cache=1G
   ```

3. **Filtered search** (`WHERE tenant = ? ORDER BY distance LIMIT 10`), with filters unrelated to the
   text (`random`) or following it (`content`: similar passages share a value, like the documents of
   one tenant), with and without a normal index on the filter column.

   ```bash
   php artisan bench:filtered --rows=50000 --m=16 --ef=100 --filters=random,content
   ```

`bench:vector` (synthetic vectors), `bench:vector-real` (one folder of markdown) and
`bench:diagnose-exact` (why an exact search without index is slow) are smaller, older experiments.

What these commands showed on one laptop (MariaDB 12.3.3, pgvector 0.8.7, 50,000 passages of mostly
PHP code and Markdown, 768 dimensions, `nomic-embed-text`, one client, two runs at most):

- **`M` matters more than anything else.** At MariaDB's default search effort, recall@10 was 82 to 86%
  with the default `M=6` (the value `vectorIndex()` uses) and 99 to 100% with `M=16`, at about the same
  query time (2 to 3 ms). The `M=16` index took about 3 to 4 times longer to build.
- **With the text form Laravel sends, MariaDB and pgvector were similar** (about 3 ms at around 99% recall).
- **Sending the query vector as binary is faster on MariaDB.** A constant `vec_fromtext()` is converted
  again for every row in the select list and `ORDER BY`
  ([MDEV-42201](https://jira.mariadb.org/browse/MDEV-42201)): exact search without index took 2,725 ms with
  `vec_fromtext(?)` and 58 ms with a binary literal; with the index, 2.6 ms and 0.7 ms.
- **Build the index after loading** when you can: 2 to 4 times faster than inserting into an indexed table.
- **Filtered search needs care on MariaDB.** Without a normal index on the filter column, MariaDB kept
  using the vector index even for very selective filters: with a filter keeping 0.1% of the rows, 3.7 to
  4.8 s per query and 70 to 76% recall, while the same query with `IGNORE INDEX` on the vector index took
  22 ms and returned the exact result. Filters that follow the content (like one tenant's documents) were
  less extreme but went the same way below about 1% of the rows. With a normal index on the filter column,
  the optimizer usually chose it for selective filters (0.5 to 1.6 ms, exact), but not always: for a content
  filter keeping about 3% of the rows it kept the vector index (19 ms, 96.6% recall instead of 4 ms, exact).
  Details on [MDEV-33412](https://jira.mariadb.org/browse/MDEV-33412?focusedCommentId=346245&page=com.atlassian.jira.plugin.system.issuetabpanels:comment-tabpanel#comment-346245).
  pgvector needed `hnsw.iterative_scan` to return all 10 rows at 3 to 10% filters.

Measure on your own data before drawing conclusions: these numbers depend on the corpus, the embedding
model, the machine and the settings.

## Things worth knowing

**Use the `mariadb` driver, never `mysql`.** Against a MariaDB server, the `mysql`
driver silently produces `char(36)` for uuid columns, refuses to create vector
indexes, and disables vector distance queries entirely.

**Do not call `Schema::ensureVectorExtensionExists()`.** It appears in Laravel's
own AI SDK documentation, but it is a `pgvector` helper and throws
`Extensions are only supported by Postgres.` on MariaDB. MariaDB needs no
extension.

**Cosine is the only metric the framework emits.** For `VEC_DISTANCE_EUCLIDEAN`,
use `whereRaw()` with a matching `DISTANCE=euclidean` index, or a package that adds
the metric.

**Tune `--similarity` before blaming the search.** `ask` defaults to `0.25`, which
is deliberately permissive for a three-file corpus. Raise it as the corpus grows.

## License

MIT (see the `LICENSE` file).
