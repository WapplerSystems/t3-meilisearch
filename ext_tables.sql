CREATE TABLE tx_scheduler_task (
    tx_wsmeilisearch_site_identifier VARCHAR(255) DEFAULT '' NOT NULL,
    tx_wsmeilisearch_rebuild         TINYINT(1) UNSIGNED DEFAULT 0 NOT NULL,
    tx_wsmeilisearch_skip_embedder   TINYINT(1) UNSIGNED DEFAULT 0 NOT NULL
);

-- Editor-controlled per-record relevance boost (0=very low … 4=very high,
-- 2=normal/default). The composite multiplier (type × record) is written
-- to the `boost` field on every document by the indexer pipeline; see
-- BoostCalculator + IndexEventListener + NewsSchemaProvider.
CREATE TABLE pages (
    tx_wsmeilisearch_boost TINYINT(1) UNSIGNED DEFAULT 2 NOT NULL,
    -- Words a visitor would search this page by, appended to the page's
    -- indexed text (see PageSearchTerms). Per language row.
    tx_wsmeilisearch_search_terms TEXT
);

CREATE TABLE tx_news_domain_model_news (
    tx_wsmeilisearch_boost TINYINT(1) UNSIGNED DEFAULT 2 NOT NULL
);

-- Knowledge resources imported by any registered SourceImporter
-- (DITA-OT XHTML drop, single-file uploads, …). One row per (topic,
-- language) — sys_language_uid + l10n_parent so translations imported
-- from sibling folders chain back to the default-language source.
-- The `identifier` is the importer-supplied natural key within a
-- single language; KnowledgeResourceSchemaProvider builds document ids
-- of the form "knowledge-<uid>" (and "knowledge-<uid>-l<n>" for
-- translations) so they align with how FileSchemaProvider handles
-- multilingual docs.
--
-- Historically called "help docs" (tx_wsmeilisearch_knowledge_resource) — renamed
-- 2026-06 to clarify the role: these are RAG-context resources, not
-- public help pages. They are indexed for grounding but hidden from
-- the FE search result list and from the RAG answer's "Sources"
-- panel. KnowledgeResourceMigration upgrade wizard renames the
-- existing table in-place; nothing is dropped or copied.
CREATE TABLE tx_wsmeilisearch_knowledge_resource (
    identifier         VARCHAR(190) DEFAULT '' NOT NULL,
    title              VARCHAR(512) DEFAULT '' NOT NULL,
    abstract           TEXT,
    body               MEDIUMTEXT,
    resource_type      VARCHAR(32)  DEFAULT '' NOT NULL,
    parent_identifier  VARCHAR(190) DEFAULT '' NOT NULL,
    source_path        VARCHAR(512) DEFAULT '' NOT NULL,
    -- Primary media (image / video) attached to the resource by the
    -- importer and copied into fileadmin/<knowledge-root>/<identifier>/.
    -- Stored as FAL count; sys_file_reference holds the link.
    media              INT(11) UNSIGNED DEFAULT '0' NOT NULL,
    tx_wsmeilisearch_boost TINYINT(1) UNSIGNED DEFAULT 2 NOT NULL,

    KEY identifier_language (identifier(64), sys_language_uid),
    KEY parent (parent_identifier(64))
);

-- RAG regression tests: editor-maintained (question, expected answer)
-- pairs that are periodically run against the configured RAG provider
-- so a model rotation / prompt tune / context-window change can't
-- silently degrade answer quality. RagTestRunner computes cosine
-- similarity between expected and actual answer via the site's
-- configured embedder; pass / fail is decided against the per-record
-- similarity_threshold. Last run's state is persisted on the row so
-- the BE List module shows a current pass / fail badge.
CREATE TABLE tx_wsmeilisearch_ragtest (
    uid                   INT(11) UNSIGNED AUTO_INCREMENT NOT NULL,
    pid                   INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    tstamp                INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    crdate                INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    deleted               SMALLINT(5) UNSIGNED DEFAULT 0 NOT NULL,
    hidden                SMALLINT(5) UNSIGNED DEFAULT 0 NOT NULL,

    title                 VARCHAR(255) DEFAULT '' NOT NULL,
    question              TEXT,
    expected_answer       TEXT,
    -- Pass threshold for cosine similarity. 0.85 is a sane default for
    -- nomic-embed-text; tune per record if a question can be answered
    -- in many wordings.
    similarity_threshold  DECIMAL(4,3) UNSIGNED DEFAULT '0.850' NOT NULL,
    -- Which site to run the test against. Empty = first site that has
    -- a RAG provider configured.
    site_identifier       VARCHAR(64) DEFAULT '' NOT NULL,
    -- Document ids that MUST appear in the retrieved context for this
    -- question, comma-separated (e.g. "help-3684"). Checked by
    -- ws_meilisearch:retrieval-check without calling an LLM: whether the
    -- right source reached the context is a yes/no question, unlike the
    -- similarity score of the finished answer. Empty = not checked.
    expected_doc_ids      VARCHAR(255) DEFAULT '' NOT NULL,
    -- How much of the retrieved context must come from the right subject
    -- area, as "<min>:<pattern>" (comma-separated for several rules). The
    -- pattern is matched case-insensitively against a document's id, title
    -- and helpSourcePath, so a DITA chapter code works as well as a word:
    --   "4:daVo"        at least 4 hits from the "Datenumgebung" chapter
    --   "3:schema"      at least 3 hits mentioning schema
    -- A single expected document can sit at rank 1 while the other four
    -- slots are filled with unrelated tool topics — that is a weak context
    -- and expected_doc_ids alone cannot see it. Empty = not checked.
    context_requirement   VARCHAR(255) DEFAULT '' NOT NULL,
    -- Persisted state of the last run — read by the BE List module so
    -- editors can see pass / fail at a glance without re-running.
    last_run_at           INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    last_score            DECIMAL(4,3) UNSIGNED DEFAULT NULL,
    last_status           VARCHAR(16) DEFAULT '' NOT NULL,
    last_actual_answer    MEDIUMTEXT,
    last_error            TEXT,

    PRIMARY KEY (uid),
    KEY parent (pid)
);

-- Search analytics: one row per non-empty FE-search query. Stores
-- aggregable, non-PII signals only (query text, result count, site,
-- language, hybrid-yes-no, source — fragment / suggest / standard).
-- No IP, no user id, no session cookie — by design so the table
-- needs zero DSGVO ceremony beyond an optional retention sweep.
-- Driven by SearchAnalyticsLogger off the AfterSearchEvent and gated
-- on meilisearch.analytics.enabled per site.
CREATE TABLE tx_wsmeilisearch_search_log (
    uid             INT(11) UNSIGNED AUTO_INCREMENT NOT NULL,
    crdate          INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    site_identifier VARCHAR(64) DEFAULT '' NOT NULL,
    language_id     INT(11) DEFAULT 0 NOT NULL,
    -- Lowercased + trimmed query — analytics aggregation is case-
    -- insensitive, otherwise "Search" and "search" split the histogram.
    query           VARCHAR(255) DEFAULT '' NOT NULL,
    result_count    INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    -- Discriminator so analytics can separate FE-search hits from
    -- suggest-dropdown probes (typed fragments) and RAG queries.
    source          VARCHAR(32) DEFAULT 'search' NOT NULL,
    -- Whether the query was hybrid (keyword + semantic).
    hybrid          TINYINT(1) UNSIGNED DEFAULT 0 NOT NULL,
    -- RAG-only columns (empty/0 for source='search'|'suggest'):
    -- the RagAnalyticsLogger writes one row per answered RAG turn.
    -- status = ok|no_context|failed; cited_count = number of sources
    -- the LLM actually cited (0 with status=ok flags a low-confidence
    -- answer worth reviewing).
    status          VARCHAR(16) DEFAULT '' NOT NULL,
    cited_count     INT(11) UNSIGNED DEFAULT 0 NOT NULL,

    -- Query CONTEXT. Without it a zero-result row is unreadable: the same
    -- query yields 138 hits unscoped and 0 inside a KB subtree, and the
    -- analytics panel only ever showed the 0. `filters` holds the visitor's
    -- facet selection as compact JSON ({"type":["file"]}), `scope_uid` the
    -- page-subtree restriction, `matching_strategy` which token rule ran.
    filters         VARCHAR(1024) DEFAULT '' NOT NULL,
    scope_uid       INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    matching_strategy VARCHAR(16) DEFAULT '' NOT NULL,
    -- Which recovery step produced the row's result_count:
    -- '' = the query matched as typed; corrected|split|join|dropped|relaxed
    -- = an alternative was applied; 'none' = nothing was found either.
    -- Turns "how often does the ladder save a search?" into one GROUP BY.
    recovery        VARCHAR(16) DEFAULT '' NOT NULL,
    -- Alternatives that were offered as chips but not auto-applied, so the
    -- editorial view can see which suggestion editors should turn into a
    -- synonym.
    alternatives    VARCHAR(512) DEFAULT '' NOT NULL,

    PRIMARY KEY (uid),
    KEY site_lang_crdate (site_identifier, language_id, crdate),
    KEY query_idx (query),
    KEY zero_results (result_count, crdate)
);

-- Hand-written knowledge for the chat assistant: facts, answers, product
-- details editors add in the backend module "Chatbot-Wissen" — typically
-- for a question the protocol shows went unanswered. Indexed by
-- KnowledgeEntrySchemaProvider as internal grounding (type
-- knowledge_resource), so it feeds the assistant without showing up as a
-- search hit or a citation. Kept apart from tx_wsmeilisearch_knowledge_resource
-- on purpose: the importer purges and rebuilds that table per language and
-- would throw manual entries away. Site scope comes from pid (the site's
-- root page); TYPO3 adds the standard columns from TCA.
CREATE TABLE tx_wsmeilisearch_knowledge_entry (
    title               VARCHAR(255) DEFAULT '' NOT NULL,
    body                MEDIUMTEXT,
    -- Synonyms / alternative wordings, comma-separated; indexed so the
    -- entry is found for phrasings the body does not contain.
    keywords            TEXT,
    -- Editor note, never indexed (why the entry exists, who confirmed it).
    notes               TEXT,
    -- Chat conversation the entry was written for, if any.
    source_conversation CHAR(32) DEFAULT '' NOT NULL,
    tx_wsmeilisearch_boost TINYINT(1) UNSIGNED DEFAULT 3 NOT NULL
);

-- Access tokens of the MCP endpoint (/_ws_meilisearch/mcp), managed in the
-- backend tab "MCP-Zugänge". Only the SHA-256 of a token is stored; the token
-- itself is shown once on creation. Each access carries its scopes, the sites
-- it may use and the backend user its writes run as.
CREATE TABLE tx_wsmeilisearch_mcp_token (
    uid             INT(11) UNSIGNED AUTO_INCREMENT NOT NULL,
    crdate          INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    tstamp          INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    deleted         SMALLINT(5) UNSIGNED DEFAULT 0 NOT NULL,
    hidden          SMALLINT(5) UNSIGNED DEFAULT 0 NOT NULL,
    title           VARCHAR(255) DEFAULT '' NOT NULL,
    token_hash      CHAR(64) DEFAULT '' NOT NULL,
    -- First characters of the token, so an access can be recognised in the
    -- list without the token being recoverable.
    token_prefix    VARCHAR(16) DEFAULT '' NOT NULL,
    -- Comma-separated McpClient::SCOPE_* values.
    scopes          VARCHAR(255) DEFAULT '' NOT NULL,
    -- Comma-separated site identifiers; empty = every site.
    sites           VARCHAR(1024) DEFAULT '' NOT NULL,
    be_user         INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    expires         INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    last_used       INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    created_by      INT(11) UNSIGNED DEFAULT 0 NOT NULL,

    PRIMARY KEY (uid),
    UNIQUE KEY token_hash (token_hash)
);

-- Chat protocol: one row per finished RAG chat turn, grouped by the
-- conversation id the chat hands to the visitor (e.g. as a contact-form
-- parameter, so support can read what was already asked). Written by
-- ChatProtocolRecorder, gated on meilisearch.rag.protocol.enabled, pruned by
-- ws_meilisearch:rag:protocol:prune after meilisearch.rag.protocol.retentionDays.
-- Unlike tx_wsmeilisearch_search_log this holds the full wording of question
-- and answer — personal data whenever visitors type it in.
CREATE TABLE tx_wsmeilisearch_rag_protocol (
    uid             INT(11) UNSIGNED AUTO_INCREMENT NOT NULL,
    crdate          INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    site_identifier VARCHAR(64) DEFAULT '' NOT NULL,
    language_id     INT(11) DEFAULT 0 NOT NULL,
    -- 32 hex digits, see Conversation::ID_PATTERN.
    conversation_id CHAR(32) DEFAULT '' NOT NULL,
    question        TEXT,
    answer          MEDIUMTEXT,
    -- ok | no_context | failed | clarify | aborted
    status          VARCHAR(16) DEFAULT '' NOT NULL,
    -- JSON list of the source ids the answer cited.
    cited_ids       TEXT,
    -- JSON list of every context hit the model saw: {id,type,title,uri}.
    sources         MEDIUMTEXT,
    -- 1 when the "ask a human" card was shown under this turn.
    escalated       TINYINT(1) UNSIGNED DEFAULT 0 NOT NULL,
    -- Where the turn came from: web (chat on the site) or mcp (an AI client
    -- through the MCP endpoint) — so test questions of the site owner do not
    -- distort the picture of what visitors ask.
    channel         VARCHAR(16) DEFAULT 'web' NOT NULL,
    -- MCP turns: uid and title of the access token (tx_wsmeilisearch_mcp_token)
    -- that asked — the title is copied so the origin stays readable after the
    -- token is revoked. 0 / empty for the web chat.
    client_uid      INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    client_title    VARCHAR(255) DEFAULT '' NOT NULL,
    -- Random key the streamed chat hands the visitor with the turn (frame
    -- "turn"); the thumbs under the answer send it back to rate exactly this
    -- row. 32 hex digits, empty for turns without feedback (MCP, off).
    turn_key        CHAR(32) DEFAULT '' NOT NULL,
    -- Visitor's verdict: 1 helpful, -1 not helpful, 0 not rated.
    rating          TINYINT(1) DEFAULT 0 NOT NULL,
    -- Reasons the visitor ticked after "not helpful" (keys from
    -- meilisearch.rag.feedback.reasons), stored as ",key1,key2," so one
    -- reason can be filtered with LIKE '%,key,%'.
    feedback_reasons VARCHAR(255) DEFAULT '' NOT NULL,
    -- Optional free text after "not helpful" (meilisearch.rag.feedback.commentMaxLength).
    feedback_comment TEXT,
    -- Path of the page the chat was opened on (from the request's Referer,
    -- same host only, no query) — so turns from a test page can be filtered.
    page_url        VARCHAR(255) DEFAULT '' NOT NULL,
    -- Campaign the visitor arrived through (utm_source of the page the chat
    -- was opened on, kept for the tab session by the widget), e.g.
    -- lis-supportmail; '' for a direct visit (LINEAR 04.12.2026).
    source          VARCHAR(64) DEFAULT '' NOT NULL,
    -- Why the turn counts as internal traffic of the site owner, '' for a
    -- visitor: backend (a logged-in backend user) or network (a client IP
    -- in meilisearch.rag.protocol.internalNetworks).
    internal        VARCHAR(16) DEFAULT '' NOT NULL,
    -- Why the answer guard withdrew the answer or asked back instead, with
    -- the start of the model's own answer ("ungrounded — In LINEAR …"), ''
    -- otherwise. A withdrawal shows the visitor only "nichts gefunden"; without
    -- the reason the same question passing once and failing once could not be
    -- told apart (LINEAR 30.11.2026).
    guard_note      TEXT,

    PRIMARY KEY (uid),
    KEY conversation (conversation_id, crdate),
    KEY turn_key (turn_key),
    KEY site_crdate (site_identifier, crdate)
);

-- One row per RagTestRunner invocation per test. Drives the
-- score-history sparkline in the BE tab + lets operators eyeball
-- the trend after a model rotation. Pruned to RagTestRunner::HISTORY_KEEP
-- entries per test on each new insert (rolling window, bounded
-- growth without per-row maintenance).
CREATE TABLE tx_wsmeilisearch_ragtest_run (
    uid             INT(11) UNSIGNED AUTO_INCREMENT NOT NULL,
    pid             INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    crdate          INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    -- Soft FK to tx_wsmeilisearch_ragtest.uid; no DBAL constraint
    -- declared because TYPO3's deleted=1 soft-delete + replicated
    -- environments make hard FKs brittle.
    test_uid        INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    status          VARCHAR(16) DEFAULT '' NOT NULL,
    score           DECIMAL(4,3) UNSIGNED DEFAULT NULL,
    actual_answer   MEDIUMTEXT,
    error_message   TEXT,

    PRIMARY KEY (uid),
    KEY test_recent (test_uid, crdate)
);
-- Editorial half of the search dictionary. The curated base list stays in
-- the site's settings.yaml (versioned, code-reviewed); rows here are the
-- additions redaction may make without a deploy, plus the machine-mined
-- candidates from DictionaryMineCommand. SearchConfigurationProvider merges
-- both into the index settings, DB rows winning over YAML for the same term.
CREATE TABLE tx_wsmeilisearch_dictionary (
    uid             INT(11) UNSIGNED AUTO_INCREMENT NOT NULL,
    pid             INT(11) DEFAULT 0 NOT NULL,
    tstamp          INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    crdate          INT(11) UNSIGNED DEFAULT 0 NOT NULL,
    deleted         SMALLINT(5) UNSIGNED DEFAULT 0 NOT NULL,
    hidden          SMALLINT(5) UNSIGNED DEFAULT 0 NOT NULL,

    -- Empty = applies to every site of the installation.
    site_identifier VARCHAR(64) DEFAULT '' NOT NULL,
    -- synonym  = term expands to `replacements` (Meilisearch `synonyms`)
    -- word     = keep as ONE token, never split (Meilisearch `dictionary`)
    -- stopword = ignore while indexing and querying (`stopWords`)
    kind            VARCHAR(16) DEFAULT 'synonym' NOT NULL,
    term            VARCHAR(190) DEFAULT '' NOT NULL,
    -- Newline- or comma-separated for `synonym`, unused otherwise.
    replacements    TEXT,
    -- candidate = mined, waiting for a human; active = pushed to the index;
    -- rejected = mined and dismissed (kept so mining doesn't re-propose it).
    state           VARCHAR(16) DEFAULT 'candidate' NOT NULL,
    -- manual | log | translation | vocabulary — where the row came from.
    source          VARCHAR(24) DEFAULT 'manual' NOT NULL,
    -- Free-text justification shown in the BE list ("0 Treffer am 07.09.,
    -- 42 s später 'fassadensysteme' mit 187 Treffern").
    evidence        VARCHAR(255) DEFAULT '' NOT NULL,
    -- Hits the proposed replacement had when mined — ranks the candidate list.
    hits            INT(11) UNSIGNED DEFAULT 0 NOT NULL,

    PRIMARY KEY (uid),
    KEY parent (pid),
    KEY lookup (site_identifier, kind, state),
    KEY term_idx (term)
);
