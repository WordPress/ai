<?php
/**
 * Decodes the active manifest of a C2PA manifest store into c2pa.decoded.
 *
 * @package WordPress\AI
 */

declare( strict_types=1 );

namespace WordPress\AI\Experiments\C2pa_Monitor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds `c2pa.decoded` from the active (last) manifest in the store.
 *
 * Decode-only: values are unverified claims, not checked signatures.
 *
 * @since 1.6.0
 *
 * @phpstan-import-type Jumbf_Superbox from Jumbf_Reader
 * @phpstan-type Actor_Name array{id: string|null, name: string|null}
 * @phpstan-type Verified_Identity array{type: string|null, name: string|null, username: string|null, uri: string|null, provider: Actor_Name|null, verified_at: string|null}
 * @phpstan-type Certificate_Name array{common_name: string|null, organization: string|null}
 * @phpstan-type Identity array{label: string|null, sig_type: string|null, role: list<string>, referenced_assertions: list<string>, credential_issuer: Actor_Name|null, verified_identities: list<Verified_Identity>, certificate: array{subject: Certificate_Name, issuer: Certificate_Name}|null}
 */
class Manifest_Decoder {
	/**
	 * jumd type UUID of a standard manifest superbox ("c2ma").
	 *
	 * @var string
	 */
	private const MANIFEST_UUID = '63326d6100110010800000aa00389b71';

	/**
	 * jumd type UUID of an update manifest superbox ("c2um").
	 *
	 * @var string
	 */
	private const UPDATE_MANIFEST_UUID = '6332756d00110010800000aa00389b71';

	/**
	 * Label of the assertion store superbox inside a manifest.
	 *
	 * @var string
	 */
	private const ASSERTION_STORE_LABEL = 'c2pa.assertions';

	/**
	 * Matches claim labels: c2pa.claim (v1) and c2pa.claim.v2.
	 *
	 * @var string
	 */
	private const CLAIM_LABEL_PATTERN = '/^c2pa\.claim(\.v2)?$/';

	/**
	 * Matches actions assertion labels, including multi-instance `__N` suffixes.
	 *
	 * @var string
	 */
	private const ACTIONS_LABEL_PATTERN = '/^c2pa\.actions(\.v2)?(__\d+)?$/';

	/**
	 * Most actions to keep in the record.
	 *
	 * @var int
	 */
	private const MAX_ACTIONS = 100;

	/**
	 * Longest string value to keep, in characters.
	 *
	 * @var int
	 */
	private const MAX_STRING_LENGTH = 256;

	/**
	 * Matches CAWG identity assertion labels, including multi-instance `__N` suffixes.
	 *
	 * @var string
	 */
	private const IDENTITY_LABEL_PATTERN = '/^cawg\.identity(__\d+)?$/';

	/**
	 * `sig_type` of an identity assertion signed with an X.509 certificate.
	 *
	 * @var string
	 */
	private const SIG_TYPE_X509 = 'cawg.x509.cose';

	/**
	 * `sig_type` of an identity assertion signed by an identity claims aggregator.
	 *
	 * @var string
	 */
	private const SIG_TYPE_ICA = 'cawg.identity_claims_aggregation';

	/**
	 * COSE header label of the X.509 certificate chain (RFC 9360).
	 *
	 * @var int
	 */
	private const COSE_HEADER_X5CHAIN = 33;

	/**
	 * Most identity assertions to keep in the record.
	 *
	 * @var int
	 */
	private const MAX_IDENTITIES = 10;

	/**
	 * Most entries to keep from any list inside an identity assertion.
	 *
	 * @var int
	 */
	private const MAX_LIST_ITEMS = 20;

	/**
	 * Largest verifiable credential payload to parse, in bytes.
	 *
	 * @var int
	 */
	private const MAX_CREDENTIAL_BYTES = 65536;

	/**
	 * Largest certificate to parse, in bytes.
	 *
	 * @var int
	 */
	private const MAX_CERTIFICATE_BYTES = 16384;

	/**
	 * Decodes the active manifest of $bytes.
	 *
	 * @since 1.6.0
	 *
	 * @param string                                          $bytes  Raw JUMBF manifest store bytes.
	 * @param list<array{stage: string, message: string}> $errors Error list; decode failures are appended.
	 * @return array{manifest_label: string|null, claim_generator: array{name: string, version: string|null}|null, digital_source_type: string|null, actions: list<array{action: string, when: string|null, softwareAgent: array{name: string, version: string|null}|null, digitalSourceType: string|null}>, identity: list<Identity>}|null
	 */
	public function decode( string $bytes, array &$errors ): ?array {
		try {
			$store = ( new Jumbf_Reader() )->parse( $bytes );
		} catch ( \UnexpectedValueException $e ) {
			$errors[] = array(
				'stage'   => 'decode_jumbf',
				'message' => $e->getMessage(),
			);
			return null;
		}

		$manifest = self::find_active_manifest( $store );
		if ( null === $manifest ) {
			$errors[] = array(
				'stage'   => 'decode_jumbf',
				'message' => esc_html__( 'The manifest store does not contain a manifest.', 'ai' ),
			);
			return null;
		}

		$decoded = array(
			'manifest_label'      => self::clean_string( $manifest['label'] ),
			'claim_generator'     => null,
			'digital_source_type' => null,
			'actions'             => array(),
			'identity'            => array(),
		);

		$claim = $this->decode_claim( $bytes, $manifest, $errors );
		if ( null !== $claim ) {
			$decoded['claim_generator'] = self::claim_generator( $claim );
		}

		$decoded['actions']             = $this->decode_actions( $bytes, $manifest, $errors );
		$decoded['digital_source_type'] = self::digital_source_type( $decoded['actions'] );
		$decoded['identity']            = $this->decode_identities( $bytes, $manifest, $errors );

		return $decoded;
	}

	/**
	 * Returns the last manifest superbox in the store.
	 *
	 * @since 1.6.0
	 *
	 * @param array<string, mixed> $store Root superbox node.
	 * @phpstan-param Jumbf_Superbox $store
	 * @return array<string, mixed>|null
	 * @phpstan-return Jumbf_Superbox|null
	 */
	private static function find_active_manifest( array $store ): ?array {
		$active = null;

		foreach ( $store['children'] as $child ) {
			if ( ! in_array( $child['uuid'], array( self::MANIFEST_UUID, self::UPDATE_MANIFEST_UUID ), true ) ) {
				continue;
			}
			$active = $child;
		}

		return $active;
	}

	/**
	 * Decodes the claim map of $manifest.
	 *
	 * @since 1.6.0
	 *
	 * @param string                                          $bytes    Raw store bytes.
	 * @param array<string, mixed>                            $manifest Manifest superbox node.
	 * @param list<array{stage: string, message: string}> $errors   Error list.
	 * @phpstan-param Jumbf_Superbox $manifest
	 * @return array<int|string, mixed>|null
	 */
	private function decode_claim( string $bytes, array $manifest, array &$errors ): ?array {
		foreach ( $manifest['children'] as $child ) {
			if ( null === $child['label'] || 1 !== preg_match( self::CLAIM_LABEL_PATTERN, $child['label'] ) ) {
				continue;
			}

			$claim = $this->decode_cbor_box( $bytes, $child, 'decode_claim', $errors );
			if ( null !== $claim && ! is_array( $claim ) ) {
				$errors[] = array(
					'stage'   => 'decode_claim',
					'message' => esc_html__( 'The claim is not a CBOR map.', 'ai' ),
				);
				return null;
			}

			return $claim;
		}

		$errors[] = array(
			'stage'   => 'decode_claim',
			'message' => esc_html__( 'The active manifest does not contain a claim.', 'ai' ),
		);
		return null;
	}

	/**
	 * Collects the actions from every actions assertion in $manifest.
	 *
	 * @since 1.6.0
	 *
	 * @param string                                          $bytes    Raw store bytes.
	 * @param array<string, mixed>                            $manifest Manifest superbox node.
	 * @param list<array{stage: string, message: string}> $errors   Error list.
	 * @phpstan-param Jumbf_Superbox $manifest
	 * @return list<array{action: string, when: string|null, softwareAgent: array{name: string, version: string|null}|null, digitalSourceType: string|null}>
	 */
	private function decode_actions( string $bytes, array $manifest, array &$errors ): array {
		$actions = array();

		foreach ( $manifest['children'] as $store ) {
			if ( self::ASSERTION_STORE_LABEL !== $store['label'] ) {
				continue;
			}

			foreach ( $store['children'] as $assertion ) {
				if ( null === $assertion['label'] || 1 !== preg_match( self::ACTIONS_LABEL_PATTERN, $assertion['label'] ) ) {
					continue;
				}

				$value = $this->decode_cbor_box( $bytes, $assertion, 'decode_assertion', $errors );
				if ( null === $value ) {
					continue;
				}

				if ( ! is_array( $value ) || ! isset( $value['actions'] ) || ! is_array( $value['actions'] ) ) {
					$errors[] = array(
						'stage'   => 'decode_assertion',
						/* translators: %s: C2PA assertion label, e.g. c2pa.actions.v2. */
						'message' => sprintf( esc_html__( '%s has no actions list.', 'ai' ), esc_html( (string) self::clean_string( $assertion['label'] ) ) ),
					);
					continue;
				}

				$agents = isset( $value['softwareAgents'] ) && is_array( $value['softwareAgents'] ) ? $value['softwareAgents'] : array();

				foreach ( $value['actions'] as $entry ) {
					$action = self::normalize_action( $entry, $agents );
					if ( null === $action ) {
						continue;
					}
					if ( count( $actions ) >= self::MAX_ACTIONS ) {
						return $actions;
					}
					$actions[] = $action;
				}
			}
		}

		return $actions;
	}

	/**
	 * Collects the CAWG identity assertions in $manifest.
	 *
	 * Only named fields are kept, so nothing else the credential carries
	 * (such as location) reaches the record. Signatures are not checked.
	 *
	 * @since x.x.x
	 *
	 * @param string                                          $bytes    Raw store bytes.
	 * @param array<string, mixed>                            $manifest Manifest superbox node.
	 * @param list<array{stage: string, message: string}> $errors   Error list.
	 * @phpstan-param Jumbf_Superbox $manifest
	 * @return list<Identity>
	 */
	private function decode_identities( string $bytes, array $manifest, array &$errors ): array {
		$identities = array();

		foreach ( $manifest['children'] as $store ) {
			if ( self::ASSERTION_STORE_LABEL !== $store['label'] ) {
				continue;
			}

			foreach ( $store['children'] as $assertion ) {
				if ( null === $assertion['label'] || 1 !== preg_match( self::IDENTITY_LABEL_PATTERN, $assertion['label'] ) ) {
					continue;
				}

				$value = $this->decode_cbor_box( $bytes, $assertion, 'decode_identity', $errors );
				if ( null === $value ) {
					continue;
				}

				$label = self::clean_string( $assertion['label'] );
				if ( ! is_array( $value ) || ! is_array( $value['signer_payload'] ?? null ) ) {
					$errors[] = array(
						'stage'   => 'decode_identity',
						/* translators: %s: CAWG assertion label, e.g. cawg.identity. */
						'message' => sprintf( esc_html__( '%s has no signer payload.', 'ai' ), esc_html( (string) $label ) ),
					);
					continue;
				}

				if ( count( $identities ) >= self::MAX_IDENTITIES ) {
					return $identities;
				}
				$identities[] = $this->normalize_identity( $value, (string) $label, $errors );
			}
		}

		return $identities;
	}

	/**
	 * Reduces a decoded identity assertion to the keys kept in the record.
	 *
	 * @since x.x.x
	 *
	 * @param array<int|string, mixed>                        $value  Decoded identity assertion map.
	 * @param string                                          $label  Assertion label.
	 * @param list<array{stage: string, message: string}> $errors Error list.
	 * @return array<string, mixed>
	 * @phpstan-return Identity
	 */
	private function normalize_identity( array $value, string $label, array &$errors ): array {
		$payload = (array) $value['signer_payload'];

		$referenced = array();
		foreach ( self::bounded_list( $payload['referenced_assertions'] ?? null ) as $uri ) {
			$url = is_array( $uri ) ? self::clean_string( $uri['url'] ?? null ) : null;
			if ( null === $url ) {
				continue;
			}

			$referenced[] = $url;
		}

		$identity = array(
			'label'                 => '' === $label ? null : $label,
			'sig_type'              => self::clean_string( $payload['sig_type'] ?? null ),
			'role'                  => self::string_list( $payload['role'] ?? null ),
			'referenced_assertions' => $referenced,
			'credential_issuer'     => null,
			'verified_identities'   => array(),
			'certificate'           => null,
		);

		$signature = $value['signature'] ?? null;
		if ( ! is_string( $signature ) || '' === $signature ) {
			return $identity;
		}

		if ( self::SIG_TYPE_ICA === $identity['sig_type'] ) {
			$credential = $this->read_credential( $signature, $label, $errors );
			if ( null !== $credential ) {
				$identity['credential_issuer']   = self::actor_name( $credential['issuer'] ?? null );
				$subject                         = is_array( $credential['credentialSubject'] ?? null ) ? $credential['credentialSubject'] : array();
				$identity['verified_identities'] = self::verified_identities( $subject['verifiedIdentities'] ?? null );
			}
		} elseif ( self::SIG_TYPE_X509 === $identity['sig_type'] ) {
			$identity['certificate'] = $this->read_certificate( $signature, $label, $errors );
		}

		return $identity;
	}

	/**
	 * Splits a COSE_Sign1 structure into its headers and payload.
	 *
	 * @since x.x.x
	 *
	 * @param string                                          $signature COSE_Sign1 bytes (tagged or untagged).
	 * @param string                                          $label     Assertion label, for error messages.
	 * @param list<array{stage: string, message: string}> $errors    Error list.
	 * @return array{headers: array<int|string, mixed>, payload: string|null}|null Protected and unprotected headers merged, protected first.
	 */
	private function read_cose_sign1( string $signature, string $label, array &$errors ): ?array {
		try {
			$cose = ( new Cbor_Decoder() )->decode( $signature );
			if ( ! is_array( $cose ) || 4 !== count( $cose ) || array_values( $cose ) !== $cose ) {
				throw new \UnexpectedValueException( esc_html__( 'The signature is not a COSE_Sign1 structure.', 'ai' ) );
			}

			$protected = array();
			if ( is_string( $cose[0] ) && '' !== $cose[0] ) {
				$protected = ( new Cbor_Decoder() )->decode( $cose[0] );
			}
			if ( ! is_array( $protected ) || ! is_array( $cose[1] ) ) {
				throw new \UnexpectedValueException( esc_html__( 'The signature headers are not CBOR maps.', 'ai' ) );
			}
		} catch ( \UnexpectedValueException $e ) {
			$errors[] = array(
				'stage'   => 'decode_identity',
				'message' => esc_html( $label ) . ': ' . $e->getMessage(),
			);
			return null;
		}

		return array(
			'headers' => $protected + $cose[1],
			'payload' => is_string( $cose[2] ) ? $cose[2] : null,
		);
	}

	/**
	 * Returns the verifiable credential embedded in an identity claims aggregation signature.
	 *
	 * @since x.x.x
	 *
	 * @param string                                          $signature COSE_Sign1 bytes.
	 * @param string                                          $label     Assertion label.
	 * @param list<array{stage: string, message: string}> $errors    Error list.
	 * @return array<string, mixed>|null
	 */
	private function read_credential( string $signature, string $label, array &$errors ): ?array {
		$cose = $this->read_cose_sign1( $signature, $label, $errors );
		if ( null === $cose ) {
			return null;
		}

		$payload    = $cose['payload'];
		$credential = null;
		if ( null !== $payload && strlen( $payload ) <= self::MAX_CREDENTIAL_BYTES ) {
			$credential = json_decode( $payload, true, 32 );
		}

		if ( ! is_array( $credential ) ) {
			$errors[] = array(
				'stage'   => 'decode_identity',
				/* translators: %s: CAWG assertion label, e.g. cawg.identity. */
				'message' => sprintf( esc_html__( '%s does not contain a readable credential.', 'ai' ), esc_html( $label ) ),
			);
			return null;
		}

		return $credential;
	}

	/**
	 * Returns the subject and issuer names of the end-entity certificate in an X.509 signature.
	 *
	 * @since x.x.x
	 *
	 * @param string                                          $signature COSE_Sign1 bytes.
	 * @param string                                          $label     Assertion label.
	 * @param list<array{stage: string, message: string}> $errors    Error list.
	 * @return array{subject: array{common_name: string|null, organization: string|null}, issuer: array{common_name: string|null, organization: string|null}}|null
	 */
	private function read_certificate( string $signature, string $label, array &$errors ): ?array {
		$cose = $this->read_cose_sign1( $signature, $label, $errors );
		if ( null === $cose ) {
			return null;
		}

		$chain = $cose['headers'][ self::COSE_HEADER_X5CHAIN ] ?? null;
		$der   = is_array( $chain ) ? ( $chain[0] ?? null ) : $chain;

		$parsed = false;
		if ( is_string( $der ) && '' !== $der && strlen( $der ) <= self::MAX_CERTIFICATE_BYTES && function_exists( 'openssl_x509_parse' ) ) {
			$pem    = "-----BEGIN CERTIFICATE-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END CERTIFICATE-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM encoding of a certificate.
			$parsed = openssl_x509_parse( $pem );
		}

		if ( ! is_array( $parsed ) ) {
			if ( function_exists( 'openssl_x509_parse' ) ) {
				$errors[] = array(
					'stage'   => 'decode_identity',
					/* translators: %s: CAWG assertion label, e.g. cawg.identity. */
					'message' => sprintf( esc_html__( '%s does not contain a readable certificate.', 'ai' ), esc_html( $label ) ),
				);
			}
			return null;
		}

		return array(
			'subject' => self::certificate_name( $parsed['subject'] ?? null ),
			'issuer'  => self::certificate_name( $parsed['issuer'] ?? null ),
		);
	}

	/**
	 * Picks the common name and organization from a parsed certificate name.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $name Subject or issuer array from openssl_x509_parse().
	 * @return array{common_name: string|null, organization: string|null}
	 */
	private static function certificate_name( $name ): array {
		$name  = is_array( $name ) ? $name : array();
		$first = static function ( $value ) {
			return is_array( $value ) ? ( $value[0] ?? null ) : $value;
		};

		return array(
			'common_name'  => self::clean_string( $first( $name['CN'] ?? null ) ),
			'organization' => self::clean_string( $first( $name['O'] ?? null ) ),
		);
	}

	/**
	 * Normalizes a credential issuer or identity provider: a URI string or an `{ id, name }` map.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $actor Raw value.
	 * @return array{id: string|null, name: string|null}|null
	 */
	private static function actor_name( $actor ): ?array {
		if ( is_array( $actor ) ) {
			$id   = self::clean_string( $actor['id'] ?? null );
			$name = self::clean_string( $actor['name'] ?? null );
		} else {
			$id   = self::clean_string( $actor );
			$name = null;
		}

		if ( null === $id && null === $name ) {
			return null;
		}

		return array(
			'id'   => $id,
			'name' => $name,
		);
	}

	/**
	 * Reduces `verifiedIdentities` entries to the keys kept in the record.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $entries Raw `verifiedIdentities` value.
	 * @return list<array{type: string|null, name: string|null, username: string|null, uri: string|null, provider: array{id: string|null, name: string|null}|null, verified_at: string|null}>
	 */
	private static function verified_identities( $entries ): array {
		$identities = array();

		foreach ( self::bounded_list( $entries ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$identities[] = array(
				'type'        => self::clean_string( $entry['type'] ?? null ),
				'name'        => self::clean_string( $entry['name'] ?? null ),
				'username'    => self::clean_string( $entry['username'] ?? null ),
				'uri'         => self::clean_string( $entry['uri'] ?? null ),
				'provider'    => self::actor_name( $entry['provider'] ?? null ),
				'verified_at' => self::clean_string( $entry['verifiedAt'] ?? null ),
			);
		}

		return $identities;
	}

	/**
	 * Returns the first MAX_LIST_ITEMS entries of $value when it is a list, else an empty list.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value Raw value.
	 * @return list<mixed>
	 */
	private static function bounded_list( $value ): array {
		if ( ! is_array( $value ) || array_values( $value ) !== $value ) {
			return array();
		}

		return array_values( array_slice( $value, 0, self::MAX_LIST_ITEMS ) );
	}

	/**
	 * Returns the cleaned strings of a list, dropping anything else.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $value Raw value.
	 * @return list<string>
	 */
	private static function string_list( $value ): array {
		$strings = array();
		foreach ( self::bounded_list( $value ) as $item ) {
			$item = self::clean_string( $item );
			if ( null === $item ) {
				continue;
			}

			$strings[] = $item;
		}
		return $strings;
	}

	/**
	 * Decodes the `cbor` content box of $superbox.
	 *
	 * @since 1.6.0
	 *
	 * @param string                                          $bytes    Raw store bytes.
	 * @param array<string, mixed>                            $superbox Superbox node.
	 * @param string                                          $stage    Error stage name.
	 * @param list<array{stage: string, message: string}> $errors   Error list.
	 * @phpstan-param Jumbf_Superbox $superbox
	 * @return mixed Decoded value, or null when there is no CBOR box or it fails to decode.
	 */
	private function decode_cbor_box( string $bytes, array $superbox, string $stage, array &$errors ) {
		$label = esc_html( (string) self::clean_string( $superbox['label'] ) );

		foreach ( $superbox['boxes'] as $box ) {
			if ( 'cbor' !== $box['type'] ) {
				continue;
			}

			try {
				return ( new Cbor_Decoder() )->decode( $bytes, $box['offset'], $box['length'] );
			} catch ( \UnexpectedValueException $e ) {
				$errors[] = array(
					'stage'   => $stage,
					'message' => $label . ': ' . $e->getMessage(),
				);
				return null;
			}
		}

		$errors[] = array(
			'stage'   => $stage,
			/* translators: %s: C2PA box label, e.g. c2pa.claim.v2. */
			'message' => sprintf( esc_html__( '%s has no CBOR content box.', 'ai' ), $label ),
		);
		return null;
	}

	/**
	 * Normalizes the claim generator of a v1 or v2 claim.
	 *
	 * @since 1.6.0
	 *
	 * @param array<int|string, mixed> $claim Decoded claim map.
	 * @return array{name: string, version: string|null}|null
	 */
	private static function claim_generator( array $claim ): ?array {
		$info = $claim['claim_generator_info'] ?? null;
		if ( is_array( $info ) && isset( $info[0] ) ) {
			$info = $info[0];
		}

		$generator = self::generator_info( $info );
		if ( null !== $generator ) {
			return $generator;
		}

		return self::generator_info( $claim['claim_generator'] ?? null );
	}

	/**
	 * Normalizes a generator string or `{ name, version }` map.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $info Raw generator value.
	 * @return array{name: string, version: string|null}|null
	 */
	private static function generator_info( $info ): ?array {
		$name    = null;
		$version = null;

		if ( is_array( $info ) ) {
			$name    = self::clean_string( $info['name'] ?? null );
			$version = self::clean_string( $info['version'] ?? null );
		} else {
			$name = self::clean_string( $info );
		}

		if ( null === $name ) {
			return null;
		}

		return array(
			'name'    => $name,
			'version' => $version,
		);
	}

	/**
	 * Reduces a raw action entry to the keys kept in the record.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed                   $entry  Raw action map.
	 * @param array<int|string, mixed> $agents The assertion's `softwareAgents` list.
	 * @return array{action: string, when: string|null, softwareAgent: array{name: string, version: string|null}|null, digitalSourceType: string|null}|null
	 */
	private static function normalize_action( $entry, array $agents ): ?array {
		if ( ! is_array( $entry ) ) {
			return null;
		}

		$action = self::clean_string( $entry['action'] ?? null );
		if ( null === $action ) {
			return null;
		}

		$agent = $entry['softwareAgent'] ?? null;
		if ( null === $agent && isset( $entry['softwareAgentIndex'] ) && is_int( $entry['softwareAgentIndex'] ) ) {
			$agent = $agents[ $entry['softwareAgentIndex'] ] ?? null;
		}

		return array(
			'action'            => $action,
			'when'              => self::clean_string( $entry['when'] ?? null ),
			'softwareAgent'     => self::generator_info( $agent ),
			'digitalSourceType' => self::clean_string( $entry['digitalSourceType'] ?? null ),
		);
	}

	/**
	 * Returns the source type of `c2pa.created`, the only action recording the asset's origin.
	 *
	 * @since 1.6.0
	 *
	 * @param list<array{action: string, when: string|null, softwareAgent: array{name: string, version: string|null}|null, digitalSourceType: string|null}> $actions Normalized actions.
	 * @return string|null
	 */
	private static function digital_source_type( array $actions ): ?string {
		foreach ( $actions as $action ) {
			if ( 'c2pa.created' === $action['action'] ) {
				return $action['digitalSourceType'];
			}
		}

		return null;
	}

	/**
	 * Returns $value truncated when it is a non-empty UTF-8 string, else null.
	 *
	 * CBOR byte strings decode to PHP strings too; this keeps binary out of the record.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function clean_string( $value ): ?string {
		if ( ! is_string( $value ) || '' === $value || ! wp_is_valid_utf8( $value ) ) {
			return null;
		}

		return mb_substr( $value, 0, self::MAX_STRING_LENGTH );
	}
}
