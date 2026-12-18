/**
 * Internal dependencies
 */
import type { LimitUsage } from '../ai-request-logs/components/LimitCell';

/**
 * Works out how much of a limit is used, matching Usage_Limit_Monitor::evaluate().
 *
 * Done here too so a changed limit or threshold shows its new state without a reload.
 *
 * @param used      Tokens used this month.
 * @param limit     Monthly token limit; 0 means none.
 * @param threshold Percentage of the limit at which to warn.
 * @return Tokens used, percentage used (rounded down), and the usage state.
 */
export const evaluateLimit = (
	used: number,
	limit: number,
	threshold: number
): LimitUsage => {
	if ( limit <= 0 ) {
		return { used, percent: 0, state: 'ok' };
	}

	const percent = Math.floor( ( used / limit ) * 100 );

	if ( used >= limit ) {
		return { used, percent, state: 'exceeded' };
	}

	return { used, percent, state: percent >= threshold ? 'warning' : 'ok' };
};
