<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal RFC 5545 ICS reader for Google Calendar exports: one-off VEVENTs
 * plus the common recurrence cases (RRULE, EXDATE, and RECURRENCE-ID
 * overrides), which Google publishes as a single master event rather than
 * one VEVENT per occurrence.
 */
class WCAL_ICS_Parser {

	/** How far ahead recurring series are expanded. */
	const HORIZON_MONTHS = 24;

	/** Safety caps so a malformed or unbounded rule can't spin forever. */
	const MAX_OCCURRENCES = 400;
	const MAX_ITERATIONS  = 5000;

	private const WEEKDAYS = array( 'SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6 );

	/**
	 * @param string $raw Raw .ics file contents.
	 * @return array[] List of ['uid','summary','location','dtstart_ts','dtend_ts']
	 */
	public static function parse( $raw ) {
		$lines   = self::unfold( $raw );
		$parsed  = array();
		$current = null;

		foreach ( $lines as $line ) {
			if ( 'BEGIN:VEVENT' === $line ) {
				$current = array( 'exdates' => array() );
				continue;
			}

			if ( 'END:VEVENT' === $line ) {
				if ( null !== $current && isset( $current['dtstart'] ) ) {
					$parsed[] = $current;
				}
				$current = null;
				continue;
			}

			if ( null === $current ) {
				continue;
			}

			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}

			$prop   = substr( $line, 0, $colon );
			$value  = substr( $line, $colon + 1 );
			$semi   = strpos( $prop, ';' );
			$name   = false !== $semi ? substr( $prop, 0, $semi ) : $prop;
			$params = false !== $semi ? substr( $prop, $semi + 1 ) : '';
			$tzid   = self::param( $params, 'TZID' );

			switch ( $name ) {
				case 'UID':
					$current['uid'] = $value;
					break;
				case 'SUMMARY':
					$current['summary'] = self::unescape_text( $value );
					break;
				case 'LOCATION':
					$current['location'] = self::unescape_text( $value );
					break;
				case 'STATUS':
					$current['status'] = strtoupper( trim( $value ) );
					break;
				case 'DTSTART':
					$dt = self::parse_datetime( $value, $tzid );
					if ( $dt ) {
						$current['dtstart']      = $dt;
						$current['is_all_day']   = (bool) preg_match( '/^\d{8}$/', trim( $value ) );
					}
					break;
				case 'DTEND':
					$dt = self::parse_datetime( $value, $tzid );
					if ( $dt ) {
						$current['dtend'] = $dt;
					}
					break;
				case 'RRULE':
					$current['rrule'] = trim( $value );
					break;
				case 'EXDATE':
					foreach ( explode( ',', $value ) as $ex ) {
						$dt = self::parse_datetime( $ex, $tzid );
						if ( $dt ) {
							$current['exdates'][] = $dt->getTimestamp();
						}
					}
					break;
				case 'RECURRENCE-ID':
					$dt = self::parse_datetime( $value, $tzid );
					if ( $dt ) {
						$current['recurrence_id'] = $dt->getTimestamp();
					}
					break;
			}
		}

		return self::build_events( $parsed );
	}

	/**
	 * Expands recurring masters into occurrences and applies the
	 * per-occurrence edits and cancellations Google publishes separately.
	 *
	 * @param array[] $parsed
	 * @return array[]
	 */
	private static function build_events( array $parsed ) {
		$tz          = wp_timezone();
		$now         = new DateTimeImmutable( 'now', $tz );
		$horizon_ts  = $now->modify( '+' . self::HORIZON_MONTHS . ' months' )->getTimestamp();
		// Keeping a small window of the recent past means an event that started
		// yesterday and runs for a week is still available to the front end.
		$collect_ts  = $now->modify( '-1 month' )->getTimestamp();

		$overrides = array();
		foreach ( $parsed as $event ) {
			if ( isset( $event['recurrence_id'], $event['uid'] ) ) {
				$overrides[ $event['uid'] ][ $event['recurrence_id'] ] = $event;
			}
		}

		$events = array();

		foreach ( $parsed as $event ) {
			if ( isset( $event['recurrence_id'] ) ) {
				continue; // Applied against its master series below.
			}
			if ( isset( $event['status'] ) && 'CANCELLED' === $event['status'] ) {
				continue;
			}

			$uid       = isset( $event['uid'] ) ? $event['uid'] : '';
			$duration  = isset( $event['dtend'] ) ? $event['dtend']->getTimestamp() - $event['dtstart']->getTimestamp() : 0;
			$series    = empty( $event['rrule'] )
				? array( $event['dtstart'] )
				: self::expand_rrule( $event['rrule'], $event['dtstart'], $horizon_ts, $collect_ts );

			foreach ( $series as $occurrence ) {
				$start_ts = $occurrence->getTimestamp();

				if ( in_array( $start_ts, $event['exdates'], true ) ) {
					continue;
				}

				$source = $event;
				if ( isset( $overrides[ $uid ][ $start_ts ] ) ) {
					$source = $overrides[ $uid ][ $start_ts ];
					if ( isset( $source['status'] ) && 'CANCELLED' === $source['status'] ) {
						continue;
					}
					$start_ts = $source['dtstart']->getTimestamp();
					$end_ts   = isset( $source['dtend'] ) ? $source['dtend']->getTimestamp() : $start_ts + $duration;
				} else {
					$end_ts = $start_ts + $duration;
				}

				$events[] = array(
					'uid'        => $uid,
					'summary'    => isset( $source['summary'] ) ? $source['summary'] : '',
					'location'   => isset( $source['location'] ) ? $source['location'] : '',
					'dtstart_ts' => $start_ts,
					'dtend_ts'   => $end_ts,
				);
			}
		}

		return $events;
	}

	/**
	 * Expands the RRULE cases Google Calendar actually emits: DAILY, WEEKLY
	 * (with BYDAY), MONTHLY (by month day or nth weekday) and YEARLY, each
	 * with optional INTERVAL, COUNT and UNTIL.
	 *
	 * @return DateTimeImmutable[]
	 */
	private static function expand_rrule( $rule, DateTimeImmutable $start, $horizon_ts, $collect_ts ) {
		$parts = array();
		foreach ( explode( ';', $rule ) as $piece ) {
			$pair = explode( '=', $piece, 2 );
			if ( 2 === count( $pair ) ) {
				$parts[ strtoupper( trim( $pair[0] ) ) ] = strtoupper( trim( $pair[1] ) );
			}
		}

		$freq = isset( $parts['FREQ'] ) ? $parts['FREQ'] : '';
		if ( ! in_array( $freq, array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			return array( $start );
		}

		$interval = isset( $parts['INTERVAL'] ) ? max( 1, (int) $parts['INTERVAL'] ) : 1;
		$count    = isset( $parts['COUNT'] ) ? max( 1, (int) $parts['COUNT'] ) : 0;
		$until_ts = PHP_INT_MAX;
		if ( isset( $parts['UNTIL'] ) ) {
			$until = self::parse_datetime( $parts['UNTIL'], '' );
			if ( $until ) {
				$until_ts = $until->getTimestamp();
			}
		}

		$bydays  = isset( $parts['BYDAY'] ) ? array_map( 'trim', explode( ',', $parts['BYDAY'] ) ) : array();
		$emitted = 0;
		$out     = array();

		// COUNT is measured from the start of the series, so every occurrence
		// has to be walked even when only later ones are collected.
		$collect = static function ( DateTimeImmutable $dt ) use ( &$out, $collect_ts ) {
			if ( $dt->getTimestamp() >= $collect_ts ) {
				$out[] = $dt;
			}
		};

		if ( 'WEEKLY' === $freq && $bydays ) {
			$offsets = array();
			foreach ( $bydays as $day ) {
				$code = substr( $day, -2 );
				if ( isset( self::WEEKDAYS[ $code ] ) ) {
					$offsets[] = self::WEEKDAYS[ $code ];
				}
			}
			sort( $offsets );

			$week_start = $start->modify( '-' . ( (int) $start->format( 'w' ) ) . ' days' );

			for ( $i = 0; $i < self::MAX_ITERATIONS; $i++ ) {
				foreach ( $offsets as $offset ) {
					$candidate = $week_start->modify( '+' . $offset . ' days' );
					if ( $candidate->getTimestamp() < $start->getTimestamp() ) {
						continue;
					}
					if ( $candidate->getTimestamp() > $until_ts || $candidate->getTimestamp() > $horizon_ts ) {
						return $out;
					}
					$collect( $candidate );
					$emitted++;
					if ( ( $count && $emitted >= $count ) || count( $out ) >= self::MAX_OCCURRENCES ) {
						return $out;
					}
				}
				$week_start = $week_start->modify( '+' . ( 7 * $interval ) . ' days' );
			}

			return $out;
		}

		$nth_weekday = null;
		if ( 'MONTHLY' === $freq && $bydays && preg_match( '/^(-?\d)([A-Z]{2})$/', $bydays[0], $m ) ) {
			$nth_weekday = array( (int) $m[1], $m[2] );
		}

		$cursor = $start;

		for ( $i = 0; $i < self::MAX_ITERATIONS; $i++ ) {
			$occurrence = $cursor;

			if ( null !== $nth_weekday ) {
				$occurrence = self::nth_weekday_of_month( $cursor, $nth_weekday[0], $nth_weekday[1] );
				if ( ! $occurrence ) {
					$cursor = self::step( $cursor, $freq, $interval, $start );
					continue;
				}
			}

			if ( $occurrence->getTimestamp() > $until_ts || $occurrence->getTimestamp() > $horizon_ts ) {
				break;
			}

			if ( $occurrence->getTimestamp() >= $start->getTimestamp() ) {
				$collect( $occurrence );
				$emitted++;
				if ( ( $count && $emitted >= $count ) || count( $out ) >= self::MAX_OCCURRENCES ) {
					break;
				}
			}

			$cursor = self::step( $cursor, $freq, $interval, $start );
		}

		return $out;
	}

	/**
	 * Advances one recurrence step. Monthly and yearly steps are anchored to
	 * the series start so a run over a short month (the 31st into February)
	 * skips that month rather than sliding onto the 1st of the next one.
	 */
	private static function step( DateTimeImmutable $cursor, $freq, $interval, DateTimeImmutable $start ) {
		switch ( $freq ) {
			case 'DAILY':
				return $cursor->modify( '+' . $interval . ' days' );
			case 'WEEKLY':
				return $cursor->modify( '+' . ( 7 * $interval ) . ' days' );
			case 'MONTHLY':
				return self::anchored_step( $cursor, $start, $interval, 'months' );
			case 'YEARLY':
			default:
				return self::anchored_step( $cursor, $start, $interval * 12, 'months' );
		}
	}

	private static function anchored_step( DateTimeImmutable $cursor, DateTimeImmutable $start, $months, $unit ) {
		$day   = (int) $start->format( 'j' );
		$first = $cursor->modify( 'first day of this month' )->modify( '+' . $months . ' ' . $unit );

		for ( $skips = 0; $skips < 48; $skips++ ) {
			$days_in_month = (int) $first->format( 't' );
			if ( $day <= $days_in_month ) {
				return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $day )
					->setTime( (int) $start->format( 'H' ), (int) $start->format( 'i' ), (int) $start->format( 's' ) );
			}
			$first = $first->modify( '+' . $months . ' ' . $unit );
		}

		return $first;
	}

	/**
	 * @return DateTimeImmutable|null nth (or -1 = last) weekday of $cursor's month.
	 */
	private static function nth_weekday_of_month( DateTimeImmutable $cursor, $nth, $weekday_code ) {
		if ( ! isset( self::WEEKDAYS[ $weekday_code ] ) || 0 === $nth ) {
			return null;
		}

		$names   = array( 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' );
		$name    = $names[ self::WEEKDAYS[ $weekday_code ] ];
		$anchor  = $nth > 0
			? $cursor->modify( 'first day of this month' )->modify( ( $nth ) . ' ' . $name )
			: $cursor->modify( 'last day of this month' )->modify( ( $nth + 1 ) . ' ' . $name );

		if ( $anchor->format( 'n' ) !== $cursor->format( 'n' ) ) {
			return null;
		}

		return $anchor->setTime( (int) $cursor->format( 'H' ), (int) $cursor->format( 'i' ), (int) $cursor->format( 's' ) );
	}

	private static function param( $params, $key ) {
		foreach ( explode( ';', $params ) as $piece ) {
			$pair = explode( '=', $piece, 2 );
			if ( 2 === count( $pair ) && strtoupper( trim( $pair[0] ) ) === $key ) {
				return trim( $pair[1], " \"'" );
			}
		}
		return '';
	}

	/**
	 * Joins RFC 5545 folded continuation lines (any line starting with a
	 * space or tab is a continuation of the previous logical line).
	 *
	 * @return string[]
	 */
	private static function unfold( $raw ) {
		$raw   = str_replace( "\r\n", "\n", $raw );
		$lines = explode( "\n", $raw );
		$out   = array();

		foreach ( $lines as $line ) {
			if ( '' === $line ) {
				continue;
			}
			if ( ( ' ' === $line[0] || "\t" === $line[0] ) && ! empty( $out ) ) {
				$out[ count( $out ) - 1 ] .= substr( $line, 1 );
			} else {
				$out[] = $line;
			}
		}

		return $out;
	}

	private static function unescape_text( $value ) {
		return preg_replace_callback(
			'/\\\\(.)/s',
			static function ( $m ) {
				switch ( $m[1] ) {
					case 'n':
					case 'N':
						return "\n";
					case ',':
						return ',';
					case ';':
						return ';';
					case '\\':
						return '\\';
					default:
						return $m[1];
				}
			},
			$value
		);
	}

	/**
	 * @param string $value ICS date or date-time value.
	 * @param string $tzid  TZID parameter, if the property carried one.
	 * @return DateTimeImmutable|null
	 */
	private static function parse_datetime( $value, $tzid = '' ) {
		$value = trim( $value );
		$zone  = self::timezone( $tzid );

		if ( preg_match( '/^\d{8}$/', $value ) ) {
			// All-day: pin to midnight in the site's zone so it groups and
			// sorts on the right day instead of inheriting the current time.
			return DateTimeImmutable::createFromFormat( '!Ymd', $value, wp_timezone() ) ?: null;
		}

		if ( preg_match( '/^\d{8}T\d{6}Z$/', $value ) ) {
			return DateTimeImmutable::createFromFormat( 'Ymd\THis\Z', $value, new DateTimeZone( 'UTC' ) ) ?: null;
		}

		if ( preg_match( '/^\d{8}T\d{6}$/', $value ) ) {
			// Local time: the property's own TZID when it has one, otherwise
			// floating, which we read as the site's timezone.
			return DateTimeImmutable::createFromFormat( 'Ymd\THis', $value, $zone ) ?: null;
		}

		return null;
	}

	private static function timezone( $tzid ) {
		if ( '' !== $tzid ) {
			try {
				return new DateTimeZone( $tzid );
			} catch ( Exception $e ) {
				// Unknown zone name — fall through to the site's timezone.
			}
		}

		return wp_timezone();
	}
}
