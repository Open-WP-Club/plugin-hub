<?php
/**
 * Verification of GitHub build provenance attestations (Sigstore bundles).
 *
 * A release built by GitHub Actions with actions/attest-build-provenance has
 * a signed SLSA provenance statement. Checking it proves that the package was
 * built by a GitHub Actions workflow of the expected repository, not only that
 * it matches a checksum published next to it: a stolen maintainer token can
 * replace a release asset and its .sha256 file, but cannot produce this
 * signature.
 *
 * What is verified, offline except for fetching the bundle:
 * - the in-toto statement names the package's SHA-256 and is SLSA provenance;
 * - the DSSE signature matches the signing certificate;
 * - the certificate was issued by Sigstore's Fulcio CA (bundled trust root)
 *   to a GitHub Actions workflow of the expected repository;
 * - Rekor's signed entry timestamp proves the signature was logged while the
 *   short-lived certificate was valid, and the log entry is this envelope.
 *
 * Merkle inclusion proofs and Rekor v2 (checkpoint-only) entries are not
 * checked; bundles without a signed entry timestamp are refused.
 *
 * @package    PluginHub
 * @subpackage PluginHub/includes
 * @since      1.9.0
 */

namespace PluginHub;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sigstore bundle verification.
 *
 * @since 1.9.0
 */
class Attestation {

	/**
	 * Accepted predicate type.
	 *
	 * @var string
	 */
	const PREDICATE_TYPE = 'https://slsa.dev/provenance/v1';

	/**
	 * OIDC issuer of GitHub Actions.
	 *
	 * @var string
	 */
	const GITHUB_ACTIONS_ISSUER = 'https://token.actions.githubusercontent.com';

	/**
	 * Fulcio certificate extensions.
	 */
	const OID_ISSUER_V1   = '1.3.6.1.4.1.57264.1.1';
	const OID_ISSUER_V2   = '1.3.6.1.4.1.57264.1.8';
	const OID_SOURCE_REPO = '1.3.6.1.4.1.57264.1.12';

	/**
	 * Decompress a Snappy block (the format of GitHub's stored bundles).
	 *
	 * @param string $data Compressed bytes.
	 * @return string|false Decompressed bytes, or false when malformed.
	 */
	public static function snappy_decode( $data ) {
		$data   = (string) $data;
		$length = strlen( $data );
		$pos    = 0;
		$size   = 0;
		$shift  = 0;

		do {
			if ( $pos >= $length || $shift > 28 ) {
				return false;
			}
			$byte   = ord( $data[ $pos++ ] );
			$size  |= ( $byte & 0x7f ) << $shift;
			$shift += 7;
		} while ( $byte & 0x80 );

		if ( $size > 16 * 1024 * 1024 ) {
			return false;
		}

		$out = '';
		while ( $pos < $length ) {
			$tag  = ord( $data[ $pos++ ] );
			$type = $tag & 3;

			if ( 0 === $type ) {
				$len = $tag >> 2;
				if ( $len >= 60 ) {
					$bytes = $len - 59;
					if ( $pos + $bytes > $length ) {
						return false;
					}
					$len = 0;
					for ( $i = 0; $i < $bytes; $i++ ) {
						$len |= ord( $data[ $pos + $i ] ) << ( 8 * $i );
					}
					$pos += $bytes;
				}
				++$len;
				if ( $pos + $len > $length ) {
					return false;
				}
				$out .= substr( $data, $pos, $len );
				$pos += $len;
				continue;
			}

			if ( 1 === $type ) {
				if ( $pos >= $length ) {
					return false;
				}
				$len    = ( ( $tag >> 2 ) & 7 ) + 4;
				$offset = ( ( $tag >> 5 ) << 8 ) | ord( $data[ $pos++ ] );
			} else {
				$bytes = 2 === $type ? 2 : 4;
				if ( $pos + $bytes > $length ) {
					return false;
				}
				$len    = ( $tag >> 2 ) + 1;
				$offset = 0;
				for ( $i = 0; $i < $bytes; $i++ ) {
					$offset |= ord( $data[ $pos + $i ] ) << ( 8 * $i );
				}
				$pos += $bytes;
			}

			$have = strlen( $out );
			if ( 0 === $offset || $offset > $have ) {
				return false;
			}
			// Copies may overlap their own output, so they are made in chunks.
			while ( $len > 0 ) {
				$chunk = substr( $out, $have - $offset, min( $len, $offset ) );
				$out  .= $chunk;
				$have += strlen( $chunk );
				$len  -= strlen( $chunk );
			}
		}

		return strlen( $out ) === $size ? $out : false;
	}

	/**
	 * Fulcio CA certificates and Rekor keys from Sigstore's trusted root.
	 *
	 * @return array{fulcio: array<int, array{0: string, 1: string}>, rekor: array<string, string>} Chains as [intermediate PEM, root PEM]; Rekor PEM keys by hex log ID.
	 */
	public static function trust_roots() {
		/**
		 * Path of the Sigstore trusted_root.json Plugin Hub verifies against.
		 *
		 * @since 1.9.0
		 * @param string $path Bundled copy.
		 */
		$path = (string) apply_filters( 'plugin_hub_sigstore_trusted_root', __DIR__ . '/data/sigstore-trusted-root.json' );
		$json = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.

		$roots = array(
			'fulcio' => array(),
			'rekor'  => array(),
		);
		if ( ! is_array( $json ) ) {
			return $roots;
		}

		foreach ( (array) ( $json['certificateAuthorities'] ?? array() ) as $ca ) {
			$chain = array_map(
				static function ( $cert ) {
					return self::pem( base64_decode( (string) ( $cert['rawBytes'] ?? '' ) ), 'CERTIFICATE' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Certificate bytes.
				},
				(array) ( $ca['certChain']['certificates'] ?? array() )
			);
			if ( 2 <= count( $chain ) ) {
				$roots['fulcio'][] = array( $chain[0], $chain[ count( $chain ) - 1 ] );
			} elseif ( 1 === count( $chain ) ) {
				$roots['fulcio'][] = array( $chain[0], $chain[0] );
			}
		}

		foreach ( (array) ( $json['tlogs'] ?? array() ) as $log ) {
			if ( 'PKIX_ECDSA_P256_SHA_256' !== ( $log['publicKey']['keyDetails'] ?? '' ) ) {
				continue;
			}
			$id = bin2hex( (string) base64_decode( (string) ( $log['logId']['keyId'] ?? '' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Key ID.

			$roots['rekor'][ $id ] = self::pem( base64_decode( (string) ( $log['publicKey']['rawBytes'] ?? '' ) ), 'PUBLIC KEY' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Key bytes.
		}

		return $roots;
	}

	/**
	 * Verify a Sigstore bundle for a package.
	 *
	 * @param array      $bundle     Decoded bundle.
	 * @param string     $sha256     Lower-case hex SHA-256 of the package.
	 * @param string     $repository Expected source repository URL, e.g. https://github.com/Open-WP-Club/x.
	 * @param array|null $trust      Trust roots; the bundled ones when null.
	 * @return true|\WP_Error
	 */
	public static function verify_bundle( array $bundle, $sha256, $repository, $trust = null ) {
		if ( ! function_exists( 'openssl_verify' ) ) {
			return self::fail( __( 'Checking build attestations needs the PHP OpenSSL extension.', 'plugin-hub' ) );
		}

		$trust = is_array( $trust ) ? $trust : self::trust_roots();

		if ( 0 !== strpos( (string) ( $bundle['mediaType'] ?? '' ), 'application/vnd.dev.sigstore.bundle' ) ) {
			return self::fail( __( 'The attestation is not a Sigstore bundle.', 'plugin-hub' ) );
		}

		// The statement must describe this package.
		$envelope = $bundle['dsseEnvelope'] ?? null;
		if ( ! is_array( $envelope ) || 'application/vnd.in-toto+json' !== ( $envelope['payloadType'] ?? '' ) || empty( $envelope['signatures'][0]['sig'] ) ) {
			return self::fail( __( 'The attestation has no signed in-toto statement.', 'plugin-hub' ) );
		}
		$payload   = base64_decode( (string) ( $envelope['payload'] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- DSSE payload.
		$statement = false !== $payload ? json_decode( $payload, true ) : null;
		if ( ! is_array( $statement ) || self::PREDICATE_TYPE !== ( $statement['predicateType'] ?? '' ) ) {
			return self::fail( __( 'The attestation is not SLSA build provenance.', 'plugin-hub' ) );
		}
		$names_package = false;
		foreach ( (array) ( $statement['subject'] ?? array() ) as $subject ) {
			if ( is_array( $subject ) && isset( $subject['digest']['sha256'] ) && hash_equals( strtolower( (string) $sha256 ), strtolower( (string) $subject['digest']['sha256'] ) ) ) {
				$names_package = true;
				break;
			}
		}
		if ( ! $names_package ) {
			return self::fail( __( 'The attestation does not cover this package.', 'plugin-hub' ) );
		}

		// Signing certificate, issued by Fulcio.
		$material = $bundle['verificationMaterial'] ?? array();
		$raw      = $material['certificate']['rawBytes'] ?? ( $material['x509CertificateChain']['certificates'][0]['rawBytes'] ?? '' );
		$leaf_pem = self::pem( (string) base64_decode( (string) $raw ), 'CERTIFICATE' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Certificate bytes.
		$leaf     = '' !== $raw ? openssl_x509_read( $leaf_pem ) : false;
		if ( false === $leaf ) {
			return self::fail( __( 'The attestation has no readable signing certificate.', 'plugin-hub' ) );
		}

		$issued = false;
		foreach ( $trust['fulcio'] as $chain ) {
			if ( 1 === openssl_x509_verify( $leaf, $chain[0] ) && 1 === openssl_x509_verify( $chain[0], $chain[1] ) ) {
				$issued = true;
				break;
			}
		}
		if ( ! $issued ) {
			return self::fail( __( 'The signing certificate was not issued by Sigstore.', 'plugin-hub' ) );
		}

		$info       = openssl_x509_parse( $leaf, false );
		$extensions = is_array( $info ) ? (array) ( $info['extensions'] ?? array() ) : array();
		$issuer     = isset( $extensions[ self::OID_ISSUER_V2 ] ) ? self::der_string( $extensions[ self::OID_ISSUER_V2 ] ) : (string) ( $extensions[ self::OID_ISSUER_V1 ] ?? '' );
		$source     = isset( $extensions[ self::OID_SOURCE_REPO ] ) ? self::der_string( $extensions[ self::OID_SOURCE_REPO ] ) : '';

		if ( self::GITHUB_ACTIONS_ISSUER !== $issuer ) {
			return self::fail( __( 'The package was not signed by a GitHub Actions workflow.', 'plugin-hub' ) );
		}
		if ( 0 !== strcasecmp( untrailingslashit( $source ), untrailingslashit( (string) $repository ) ) ) {
			/* translators: 1: Repository the package was built from, 2: Expected repository. */
			return self::fail( sprintf( __( 'The package was built from %1$s, not %2$s.', 'plugin-hub' ), '' !== $source ? $source : '?', $repository ) );
		}

		// DSSE signature over the pre-authentication encoding.
		$pae       = 'DSSEv1 ' . strlen( $envelope['payloadType'] ) . ' ' . $envelope['payloadType'] . ' ' . strlen( $payload ) . ' ' . $payload;
		$signature = base64_decode( (string) $envelope['signatures'][0]['sig'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Signature bytes.
		$key       = openssl_pkey_get_public( $leaf );
		if ( false === $signature || false === $key || 1 !== openssl_verify( $pae, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			return self::fail( __( 'The attestation signature is invalid.', 'plugin-hub' ) );
		}

		// Rekor: the signature was logged while the certificate was valid.
		$entry = $material['tlogEntries'][0] ?? null;
		$set   = is_array( $entry ) ? (string) ( $entry['inclusionPromise']['signedEntryTimestamp'] ?? '' ) : '';
		if ( '' === $set ) {
			return self::fail( __( 'The attestation has no signed transparency log timestamp that Plugin Hub can check.', 'plugin-hub' ) );
		}
		$log_id = bin2hex( (string) base64_decode( (string) ( $entry['logId']['keyId'] ?? '' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Key ID.
		if ( ! isset( $trust['rekor'][ $log_id ] ) ) {
			return self::fail( __( 'The attestation was logged in an unknown transparency log.', 'plugin-hub' ) );
		}
		$time      = (int) ( $entry['integratedTime'] ?? 0 );
		$canonical = (string) wp_json_encode(
			array(
				'body'           => (string) ( $entry['canonicalizedBody'] ?? '' ),
				'integratedTime' => $time,
				'logID'          => $log_id,
				'logIndex'       => (int) ( $entry['logIndex'] ?? 0 ),
			),
			JSON_UNESCAPED_SLASHES
		);
		if ( 1 !== openssl_verify( $canonical, (string) base64_decode( $set ), $trust['rekor'][ $log_id ], OPENSSL_ALGO_SHA256 ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Signature bytes.
			return self::fail( __( 'The transparency log timestamp is invalid.', 'plugin-hub' ) );
		}
		if ( $time < (int) ( $info['validFrom_time_t'] ?? PHP_INT_MAX ) || $time > (int) ( $info['validTo_time_t'] ?? 0 ) ) {
			return self::fail( __( 'The package was signed outside the validity of its certificate.', 'plugin-hub' ) );
		}

		// The log entry must be this envelope.
		$body       = json_decode( (string) base64_decode( (string) $entry['canonicalizedBody'] ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Log entry.
		$logged_sig = is_array( $body ) ? (string) ( $body['spec']['signatures'][0]['signature'] ?? '' ) : '';
		$logged_pay = is_array( $body ) ? (string) ( $body['spec']['payloadHash']['value'] ?? '' ) : '';
		if ( 'dsse' !== ( $body['kind'] ?? '' ) || ! hash_equals( hash( 'sha256', $payload ), strtolower( $logged_pay ) ) || base64_decode( $logged_sig ) !== $signature ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Signature bytes.
			return self::fail( __( 'The transparency log entry does not match the attestation.', 'plugin-hub' ) );
		}

		return true;
	}

	/**
	 * Value of a DER-encoded string extension, as openssl_x509_parse() returns it.
	 *
	 * @param string $value Raw extension value.
	 * @return string
	 */
	public static function der_string( $value ) {
		$value = (string) $value;
		if ( strlen( $value ) < 2 || ! in_array( ord( $value[0] ), array( 0x0c, 0x13, 0x16 ), true ) ) {
			return $value;
		}
		$length = ord( $value[1] );
		$offset = 2;
		if ( $length & 0x80 ) {
			$bytes  = $length & 0x7f;
			$length = 0;
			for ( $i = 0; $i < $bytes; $i++ ) {
				$length = ( $length << 8 ) | ord( $value[ 2 + $i ] ?? "\0" );
			}
			$offset += $bytes;
		}
		return (string) substr( $value, $offset, $length );
	}

	/**
	 * PEM encoding of DER bytes.
	 *
	 * @param string $der   DER bytes.
	 * @param string $label PEM label.
	 * @return string
	 */
	private static function pem( $der, $label ) {
		$body = chunk_split( base64_encode( (string) $der ), 64, "\n" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM encoding.
		return '-----BEGIN ' . $label . "-----\n" . $body . '-----END ' . $label . "-----\n";
	}

	/**
	 * Verification error.
	 *
	 * @param string $message Reason.
	 * @return \WP_Error
	 */
	private static function fail( $message ) {
		return new \WP_Error( 'plugin_hub_attestation_invalid', $message );
	}
}
