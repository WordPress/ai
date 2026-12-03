/**
 * Internal dependencies
 */
import type { LimitState } from '../ai-request-logs/status';

export interface SiteLimit {
	/** Monthly token limit for the whole site; 0 means none. */
	limit: number;
	/** Percentage of a limit at which administrators are warned. */
	threshold: number;
	/** Tokens used this month. */
	used: number;
	/** Option names the limit and threshold are saved under. */
	settings: {
		limit: string;
		threshold: string;
	};
}

export interface SourceMonthlyUsage {
	source: string;
	type: string;
	slug: string;
	name: string;
	used: number;
}

export interface SourceLimitStatus extends SourceMonthlyUsage {
	limit: number;
	percent: number;
	state: LimitState;
}

export interface RoleLimit {
	role: string;
	name: string;
	limit: number;
}

export interface UserLimitStatus {
	user_id: number;
	name: string;
	roles: string[];
	limit: number;
	used: number;
	percent: number;
	state: LimitState;
}

export interface RoleLimitsData {
	roles: RoleLimit[];
	users: UserLimitStatus[];
	resets_at: string;
}

export interface UsageLimitsSettings {
	rest: {
		nonce: string;
		root: string;
		routes: {
			settings: string;
			sourceLimits: string;
			roleLimits: string;
		};
	};
	resetsAt: string;
	siteLimit: SiteLimit;
	sources: SourceMonthlyUsage[];
	sourceLimits: SourceLimitStatus[];
	roleLimits: RoleLimitsData | null;
	logsUrl: string;
	connectorApprovalUrl: string | null;
}

declare global {
	interface Window {
		aiUsageLimitsSettings?: UsageLimitsSettings;
	}
}
