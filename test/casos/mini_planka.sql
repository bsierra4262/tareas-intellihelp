-- Fixture sintético (datos inventados) con el mismo formato que un pg_dump de Planka.

CREATE TABLE public.user_account (
    id bigint DEFAULT public.next_id() NOT NULL,
    email text NOT NULL,
    password text,
    role text NOT NULL,
    name text NOT NULL,
    username text,
    avatar jsonb,
    phone text,
    organization text,
    language text,
    subscribe_to_own_cards boolean NOT NULL,
    subscribe_to_card_when_commenting boolean NOT NULL,
    turn_off_recent_card_highlighting boolean NOT NULL,
    enable_favorites_by_default boolean NOT NULL,
    default_editor_mode text NOT NULL,
    default_home_view text NOT NULL,
    default_projects_order text NOT NULL,
    is_sso_user boolean NOT NULL,
    is_deactivated boolean NOT NULL,
    created_at timestamp without time zone,
    updated_at timestamp without time zone,
    password_changed_at timestamp without time zone,
    terms_signature text,
    terms_accepted_at timestamp without time zone,
    api_key_prefix text,
    api_key_hash text,
    api_key_created_at timestamp without time zone
);

CREATE TABLE public.project (
    id bigint DEFAULT public.next_id() NOT NULL,
    owner_project_manager_id bigint,
    background_image_id bigint,
    name text NOT NULL,
    description text,
    background_type text,
    background_gradient text,
    is_hidden boolean NOT NULL,
    created_at timestamp without time zone,
    updated_at timestamp without time zone
);

CREATE TABLE public.board (
    id bigint DEFAULT public.next_id() NOT NULL,
    project_id bigint NOT NULL,
    "position" double precision NOT NULL,
    name text NOT NULL,
    default_view text NOT NULL,
    default_card_type text NOT NULL,
    limit_card_types_to_default_one boolean NOT NULL,
    always_display_card_creator boolean NOT NULL,
    created_at timestamp without time zone,
    updated_at timestamp without time zone,
    expand_task_lists_by_default boolean NOT NULL,
    display_card_ages boolean NOT NULL
);

CREATE TABLE public.list (
    id bigint DEFAULT public.next_id() NOT NULL,
    board_id bigint NOT NULL,
    type text NOT NULL,
    "position" double precision,
    name text,
    color text,
    created_at timestamp without time zone,
    updated_at timestamp without time zone
);

CREATE TABLE public.card (
    id bigint DEFAULT public.next_id() NOT NULL,
    board_id bigint NOT NULL,
    list_id bigint NOT NULL,
    creator_user_id bigint,
    prev_list_id bigint,
    cover_attachment_id bigint,
    type text NOT NULL,
    "position" double precision,
    name text NOT NULL,
    description text,
    due_date timestamp without time zone,
    stopwatch jsonb,
    created_at timestamp without time zone,
    updated_at timestamp without time zone,
    list_changed_at timestamp without time zone,
    comments_total integer NOT NULL,
    is_closed boolean NOT NULL,
    is_due_completed boolean
);

CREATE TABLE public.webhook (
    id bigint DEFAULT public.next_id() NOT NULL,
    board_id bigint,
    name text NOT NULL,
    url text NOT NULL,
    access_token text,
    events text[],
    excluded_events text[],
    created_at timestamp without time zone,
    updated_at timestamp without time zone
);

CREATE TABLE public.session (
    id bigint DEFAULT public.next_id() NOT NULL,
    user_id bigint NOT NULL,
    access_token text,
    http_only_token text,
    remote_address text NOT NULL,
    user_agent text,
    created_at timestamp without time zone,
    updated_at timestamp without time zone,
    deleted_at timestamp without time zone,
    pending_token text
);

CREATE TABLE public.migration (
    id integer NOT NULL,
    name character varying(255),
    batch integer,
    migration_time timestamp with time zone
);

COPY public.user_account (id, email, password, role, name, username, avatar, phone, organization, language, subscribe_to_own_cards, subscribe_to_card_when_commenting, turn_off_recent_card_highlighting, enable_favorites_by_default, default_editor_mode, default_home_view, default_projects_order, is_sso_user, is_deactivated, created_at, updated_at, password_changed_at, terms_signature, terms_accepted_at, api_key_prefix, api_key_hash, api_key_created_at) FROM stdin;
1819217979389248799	ana.prueba@example.com	\N	admin	Ana Prueba	anaprueba	{"size": 826396, "extension": "png", "uploadedFileId": "ec25362f-a675-482e-8e87-9d0230e822cd"}	\N	ACME S.A.	es-ES	f	t	f	t	wysiwyg	groupedProjects	byDefault	f	f	2026-07-14 20:01:22.856	2026-07-27 12:50:13.761	\N	\N	\N	\N	\N	\N
1818407617232372737	beto.ejemplo@example.com	\N	boardUser	Beto Ejemplo 😀	betoejemplo	\N	\N	ACME S.A.	es-ES	f	t	f	t	wysiwyg	groupedProjects	byDefault	f	f	2026-07-14 20:01:22.856	2026-07-27 12:50:13.761	\N	\N	\N	\N	\N	\N
\.

COPY public.project (id, owner_project_manager_id, background_image_id, name, description, background_type, background_gradient, is_hidden, created_at, updated_at) FROM stdin;
1818472081403151399	\N	\N	Proyecto Demo	Línea 1\nLínea 2\tcon tab y barra \\	\N	\N	f	2026-07-14 20:01:22.856	\N
\.

COPY public.board (id, project_id, "position", name, default_view, default_card_type, limit_card_types_to_default_one, always_display_card_creator, created_at, updated_at, expand_task_lists_by_default, display_card_ages) FROM stdin;
1831753673819031227	1818472081403151399	65536	Semana 1 · 01–07/08	kanban	project	f	f	2026-08-01 03:07:34.088	\N	f	f
\.

COPY public.list (id, board_id, type, "position", name, color, created_at, updated_at) FROM stdin;
1831753673860974269	1831753673819031227	archive	\N	\N	\N	2026-08-01 03:07:34.092	\N
1818473365472543790	1831753673819031227	active	65536.5	Pendientes	\N	2026-08-01 03:07:34.100	2026-08-02 10:00:00.5
\.

COPY public.card (id, board_id, list_id, creator_user_id, prev_list_id, cover_attachment_id, type, "position", name, description, due_date, stopwatch, created_at, updated_at, list_changed_at, comments_total, is_closed, is_due_completed) FROM stdin;
1823434694511822128	1831753673819031227	1818473365472543790	1818407617232372737	\N	\N	project	1114112	Instalar VPN	\N	\N	\N	2026-07-20 15:39:14.471	\N	2026-07-20 15:39:14.467	0	f	\N
1823434694511822129	1831753673819031227	1818473365472543790	1818407617232372737	\N	\N	project	1179648	Tarjeta con emoji 🚀 y ñ	Descripción con \\ barra y\nsalto	\N	{"total": 0, "startedAt": "2026-07-20T15:00:00.000Z", "nota": "🚀 ok"}	2026-07-20 15:39:14.471	\N	2026-07-20 15:39:14.467	0	t	\N
1823434694511822130	1831753673819031227	1818473365472543790	1818407617232372737	\N	\N	project	1.5e-05	Posición chica	\N	\N	\N	2026-07-20 15:39:14.471	\N	2026-07-20 15:39:14.467	0	f	\N
\.

COPY public.webhook (id, board_id, name, url, access_token, events, excluded_events, created_at, updated_at) FROM stdin;
1850000000000000001	1831753673819031227	Hook	https://example.com/h	\N	{cardCreate,"card Update"}	{}	2026-07-20 15:39:14.471	\N
\.

COPY public.session (id, user_id, access_token, http_only_token, remote_address, user_agent, created_at, updated_at, deleted_at, pending_token) FROM stdin;
1860000000000000001	1819217979389248799	tok-falso	\N	127.0.0.1	agente	\N	\N	\N	\N
\.

COPY public.migration (id, name, batch, migration_time) FROM stdin;
1	20180721187253_create_next_id_function.js	1	2026-07-13 17:00:00.000+00
\.

SELECT pg_catalog.setval('public.next_id_seq', 5, true);
