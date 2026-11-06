declare const alphaChatAdmin: {
	restUrl: string;
	restNonce: string;
	version: string;
};

type ApiInit = Omit< RequestInit, 'body' | 'headers' > & {
	body?: unknown;
	query?: Record< string, string | number | undefined >;
	headers?: Record< string, string >;
};

async function api< T >( path: string, init: ApiInit = {} ): Promise< T > {
	const url = new URL(
		`${ alphaChatAdmin.restUrl }${ path }`,
		window.location.origin
	);
	if ( init.query ) {
		Object.entries( init.query ).forEach( ( [ key, value ] ) => {
			if ( value === undefined ) {
				return;
			}
			url.searchParams.set( key, String( value ) );
		} );
	}

	const response = await fetch( url.toString(), {
		...init,
		headers: {
			'X-WP-Nonce': alphaChatAdmin.restNonce,
			...( init.body !== undefined
				? { 'Content-Type': 'application/json' }
				: {} ),
			...( init.headers ?? {} ),
		},
		body: init.body !== undefined ? JSON.stringify( init.body ) : undefined,
		credentials: 'same-origin',
	} );

	const refreshed = response.headers.get( 'X-WP-Nonce' );
	if ( refreshed ) {
		alphaChatAdmin.restNonce = refreshed;
	}

	const raw = await response.text();
	const data = raw ? JSON.parse( raw ) : null;

	if ( ! response.ok ) {
		const message =
			data?.message ?? `Request failed (${ response.status })`;
		throw new Error( message );
	}

	return data as T;
}

export type ProviderId = 'openai' | 'anthropic' | 'xai' | 'deepseek';

export type CatalogModel = {
	id: string;
	label: string;
};

export type CatalogPreset = {
	chat_model: string;
	temperature: number;
	max_response_tokens: number;
	reasoning_effort?: string;
};

export type CatalogProvider = {
	id: string;
	label: string;
	secret_key: string;
	models: CatalogModel[];
	presets: Record< 'fast' | 'balanced' | 'quality', CatalogPreset >;
};

export type CatalogEmbeddingProvider = {
	id: string;
	label: string;
	secret_key: string;
	models: CatalogModel[];
};

export type ModelCatalog = {
	providers: CatalogProvider[];
	embeddings: CatalogEmbeddingProvider[];
	reasoning: CatalogModel[];
};

export type LauncherDevices = {
	desktop: boolean;
	tablet: boolean;
	mobile: boolean;
};

export type LauncherOffset = {
	bottom: number;
	side: number;
	mobile_bottom: number;
	mobile_side: number;
};

export type LogEntry = {
	id: number;
	level: 'error' | 'warning';
	message: string;
	context: Record< string, unknown > | null;
	source: string;
	created_at: string;
};

export type LogList = {
	items: LogEntry[];
	total: number;
	counts: { error: number; warning: number; total: number };
};

export type Settings = {
	llm_provider: ProviderId | string;
	chat_enabled: boolean;
	show_launcher: boolean;
	moderation_enabled: boolean;
	openai_api_key: string;
	anthropic_api_key: string;
	xai_api_key: string;
	deepseek_api_key: string;
	voyage_api_key: string;
	chat_model: string;
	reasoning_effort: string;
	embedding_provider: string;
	embedding_model: string;
	temperature: number;
	top_p: number;
	max_response_tokens: number;
	max_context_chunks: number;
	chunk_size_tokens: number;
	chunk_overlap_tokens: number;
	similarity_score_threshold: number;
	welcome_message: string;
	fallback_message: string;
	system_prompt: string;
	predefined_questions: string[];
	colors: Record< string, string >;
	launcher_nudge: string;
	launcher_position: 'left' | 'center' | 'right';
	launcher_devices: LauncherDevices;
	launcher_offset: LauncherOffset;
	ai_thread_titles: boolean;
	brand_name: string;
	contact_form_enabled: boolean;
	contact_cta_label: string;
	contact_success_message: string;
	contact_notify_email: string;
	answer_length: 'short' | 'balanced' | 'detailed';
	topic_scope: 'site' | 'content' | 'open';
	ask_clarifying: boolean;
	suggest_handoff: boolean;
	response_rules: string;
	task_models: Record< string, TaskChoice >;
	message_max_chars: number;
	max_turns: number;
	daily_token_budget: number;
	retention_days: number;
	knowledge_post_types: string[];
	knowledge_hidden_fields: string;
	gap_summaries: boolean;
	launcher_places: string[];
	launcher_paths: string;
	launcher_exclude: string;
};

export type TaskChoice = {
	model: string;
	reasoning: string;
};

export type Option = {
	value: string;
	label: string;
};

export type SettingsMeta = {
	locked: string[];
	answer_lengths: Option[];
	topic_scopes: Option[];
	tasks: { id: string; label: string; hint: string }[];
	reasoning: string[];
	placements: Option[];
	post_types: Option[];
	models: { checked: number; errors: Record< string, string > };
	budget_today: number;
	gap_days: number;
};

export type TestResult = {
	ok: boolean;
	message: string;
	seconds: number;
	reply: string;
	tokens: number;
};

export type TestResponse = {
	chat: TestResult;
	search: TestResult | null;
	tasks: { label: string; result: TestResult }[];
};

export type GapTopic = {
	topic: string;
	count: number;
	summary: string;
	doc: string;
	examples: string[];
};

export type Insights = {
	days: number;
	questions: { question: string; thread: string; at: string }[];
	summary: {
		at: number;
		questions: number;
		model: string;
		topics: GapTopic[];
		error: string;
	} | null;
	enabled: boolean;
	budget: { used: number; limit: number };
};

export type KnowledgeStatus = {
	types: {
		type: string;
		label: string;
		published: number;
		learned: number;
		nothing: number;
	}[];
	sweep: {
		time: number;
		learned: number;
		unchanged: number;
		forgotten: number;
		waiting: number;
		failed: number;
	} | null;
	search: {
		active: string;
		target: string;
		progress: { missing: number; total: number };
	};
	queue: QueueStats;
};

export type Faq = {
	id: number;
	question: string;
	answer: string;
	sort_order: number;
	enabled: boolean;
	created_at: string;
	updated_at: string;
};

export type FaqImportPair = {
	question: string;
	answer: string;
	duplicate: boolean;
};

export type FaqImportPage = {
	url: string;
	title: string;
	source: string;
	pairs: FaqImportPair[];
	error?: string;
};

export type Contact = {
	id: number;
	thread_uuid: string;
	name: string;
	email: string;
	message: string;
	user_id: number | null;
	status: string;
	created_at: string;
};

export type Stats = {
	chunks: number;
	posts: number;
};

export type SettingsResponse = {
	settings: Settings;
	stats: Stats;
	catalog: ModelCatalog;
	meta: SettingsMeta;
};

export type KbItem = {
	id: number;
	title: string;
	type: string;
	status: string;
	url: string;
	modified: string;
	indexed: boolean;
	chunk_count: number;
	last_indexed: number;
	index_error: string;
};

export type KbList = {
	items: KbItem[];
	total: number;
	total_pages: number;
};

export type Thread = {
	id: number;
	uuid: string;
	user_id: number | null;
	title: string;
	origin_url: string;
	message_count: number;
	created_at: string;
	updated_at: string;
};

export type Message = {
	id: number;
	thread_id: number;
	role: string;
	content: string;
	token_count: number;
	metadata: unknown;
	created_at: string;
};

export type ChartData = {
	labels: string[];
	messages: number[];
	sessions: number[];
};

export type QueueStats = {
	pending: number;
	in_progress: number;
	complete: number;
	failed: number;
};

export type DashboardData = {
	stats: Stats;
	queue: QueueStats;
	chart: ChartData;
};

export const adminApi = {
	getDashboard: ( days: number ) =>
		api< DashboardData >( '/dashboard', { query: { days } } ),
	getSettings: () => api< SettingsResponse >( '/settings' ),
	saveSettings: ( data: Partial< Settings > ) =>
		api< SettingsResponse >( '/settings', {
			method: 'POST',
			body: { data },
		} ),
	testConnection: ( body: {
		model: string;
		embedding: string;
		keys: Record< string, string >;
		tasks: Record< string, string >;
	} ) => api< TestResponse >( '/ai/test', { method: 'POST', body } ),
	refreshModels: () =>
		api< {
			catalog: ModelCatalog;
			models: SettingsMeta[ 'models' ];
		} >( '/ai/models/refresh', { method: 'POST' } ),
	getInsights: () => api< Insights >( '/insights' ),
	summarizeInsights: () =>
		api< Insights & { ok: boolean } >( '/insights/summarize', {
			method: 'POST',
		} ),
	getKnowledgeStatus: () =>
		api< KnowledgeStatus >( '/knowledge-base/status' ),
	forgetType: ( postType: string ) =>
		api< { forgotten: number } >( '/knowledge-base/forget-type', {
			method: 'POST',
			body: { post_type: postType },
		} ),
	listKnowledgeBase: ( params: {
		search?: string;
		post_type?: string;
		indexed?: 'any' | 'yes' | 'no';
		page?: number;
		per_page?: number;
	} ) => api< KbList >( '/knowledge-base', { query: params } ),
	addToKnowledgeBase: ( postId: number ) =>
		api< { queued: boolean; post_id: number } >(
			`/knowledge-base/${ postId }`,
			{ method: 'POST' }
		),
	removeFromKnowledgeBase: ( postId: number ) =>
		api< { removed: boolean; post_id: number } >(
			`/knowledge-base/${ postId }`,
			{ method: 'DELETE' }
		),
	reindexAll: () =>
		api< { queued: number } >( '/knowledge-base/reindex-all', {
			method: 'POST',
		} ),
	listPostTypes: () =>
		api< { items: { slug: string; label: string }[] } >(
			'/knowledge-base/post-types'
		),
	listLogs: ( params: {
		page?: number;
		per_page?: number;
		level?: string;
	} ) => api< LogList >( '/logs', { query: params } ),
	clearLogs: () =>
		api< { deleted: number } >( '/logs', { method: 'DELETE' } ),
	bulkKnowledgeBase: ( action: 'add' | 'remove', postIds: number[] ) =>
		api< { queued: number; removed: number } >( '/knowledge-base/bulk', {
			method: 'POST',
			body: { action, post_ids: postIds },
		} ),
	indexRemaining: () =>
		api< { queued: number } >( '/knowledge-base/index-remaining', {
			method: 'POST',
		} ),
	getQueueStats: () =>
		api< {
			pending: number;
			in_progress: number;
			complete: number;
			failed: number;
		} >( '/knowledge-base/queue' ),
	processQueue: () =>
		api< {
			before: {
				pending: number;
				in_progress: number;
				complete: number;
				failed: number;
			};
			after: {
				pending: number;
				in_progress: number;
				complete: number;
				failed: number;
			};
			processed: number;
		} >( '/knowledge-base/queue', { method: 'POST' } ),
	listThreads: ( page: number, perPage: number ) =>
		api< { items: Thread[]; total: number } >( '/threads', {
			query: { page, per_page: perPage },
		} ),
	getThread: ( id: number ) =>
		api< { thread: Thread; messages: Message[] } >( `/threads/${ id }` ),
	deleteThread: ( id: number ) =>
		api< { deleted: boolean } >( `/threads/${ id }`, { method: 'DELETE' } ),
	getChart: ( days: number ) =>
		api< ChartData >( '/threads/chart', { query: { days } } ),
	listContacts: ( page: number, perPage: number ) =>
		api< { items: Contact[]; total: number } >( '/contacts', {
			query: { page, per_page: perPage },
		} ),
	deleteContact: ( id: number ) =>
		api< { deleted: boolean } >( `/contacts/${ id }`, {
			method: 'DELETE',
		} ),
	listFaqs: () => api< { items: Faq[] } >( '/faqs' ),
	createFaq: ( data: {
		question: string;
		answer: string;
		enabled: boolean;
		sort_order: number;
	} ) =>
		api< { id: number; item: Faq } >( '/faqs', {
			method: 'POST',
			body: data,
		} ),
	updateFaq: (
		id: number,
		data: Partial< Omit< Faq, 'id' | 'created_at' | 'updated_at' > >
	) => api< { item: Faq } >( `/faqs/${ id }`, { method: 'PUT', body: data } ),
	deleteFaq: ( id: number ) =>
		api< { deleted: boolean } >( `/faqs/${ id }`, { method: 'DELETE' } ),
	previewFaqImport: ( urls: string[] ) =>
		api< { pages: FaqImportPage[] } >( '/faqs/preview', {
			method: 'POST',
			body: { urls },
		} ),
	importFaqs: ( items: { question: string; answer: string }[] ) =>
		api< { created: number; skipped: number; items: Faq[] } >(
			'/faqs/import',
			{
				method: 'POST',
				body: { items },
			}
		),
};
