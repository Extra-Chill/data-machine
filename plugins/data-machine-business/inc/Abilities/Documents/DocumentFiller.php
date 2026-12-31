<?php
/**
 * Fill WordprocessingML with source-range edits rather than reserializing XML.
 *
 * @package DataMachineBusiness
 */

// phpcs:disable WordPress.Files.FileName -- PSR-4 class layout.

namespace DataMachineBusiness\Abilities\Documents;

use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DOMDocument;
use DOMElement;
use RuntimeException;
use ZipArchive;

// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Checked native I/O failures become generic ability errors, not PHP warnings containing private paths.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOM and ZipArchive properties.

defined( 'ABSPATH' ) || exit;

/** Validates and fills a macro-free DOCX package. */
final class DocumentFiller {

	private const ZIP_LIMIT   = 16 * 1024 * 1024;
	private const TOTAL_LIMIT = 32 * 1024 * 1024;
	private const XML_LIMIT   = 4 * 1024 * 1024;
	private const WORD_NS     = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	private const TYPES_NS    = 'http://schemas.openxmlformats.org/package/2006/content-types';
	private const RELS_NS     = 'http://schemas.openxmlformats.org/package/2006/relationships';
	private const MAIN_REL    = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument';
	private const FIELD       = '/\{\{([#\/]?)([A-Za-z_][A-Za-z0-9_-]*)\}\}/';

	/** Snapshot and hash the same bytes that will be rendered. Remove failed outputs. */
	public function fill( string $source, array $values, string $filename ): array|\WP_Error {
		if ( ! class_exists( ZipArchive::class ) || ! class_exists( DOMDocument::class ) ) {
			return new \WP_Error( 'document_extensions_required', 'Filling documents requires PHP ZipArchive and DOM.' );
		}
		if ( str_contains( $source, '://' ) || 'docx' !== strtolower( pathinfo( $source, PATHINFO_EXTENSION ) ) || ! is_file( $source ) ) {
			return new \WP_Error( 'document_invalid_template', 'Use a local .docx attachment (macro-enabled files are not supported).' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a bounded snapshot of a local media file.
		$bytes = @file_get_contents( $source, false, null, 0, self::ZIP_LIMIT + 1 );
		if ( false === $bytes || strlen( $bytes ) > self::ZIP_LIMIT ) {
			return new \WP_Error( 'document_invalid_template', 'The template could not be read or exceeds the 16 MiB archive limit.' );
		}

		$manager = new DirectoryManager();
		$base    = $manager->get_filled_documents_directory();
		if ( str_contains( $base, '://' ) || is_link( $base ) || ! PrivateFilesBackend::is_outside_web_roots( dirname( $base ) ) || ! $manager->ensure_directory_exists( $base ) ) {
			return new \WP_Error( 'document_storage_unavailable', 'Filling documents requires a filesystem-backed Data Machine private files root for email attachments.' );
		}

		$directory = $base . '/' . bin2hex( random_bytes( 16 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a unique directory atomically for ZipArchive.
		if ( ! @mkdir( $directory, 0770 ) ) {
			return new \WP_Error( 'document_storage_unavailable', 'Could not create a private document directory.' );
		}

		$path    = $directory . '/' . $filename;
		$zip     = new ZipArchive();
		$opened  = false;
		$success = false;
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- ZipArchive needs a real local file.
			if ( strlen( $bytes ) !== @file_put_contents( $path, $bytes ) ) {
				return new \WP_Error( 'document_storage_unavailable', 'Could not write the private document.' );
			}
			if ( true !== $zip->open( $path, ZipArchive::CHECKCONS ) ) {
				throw new RuntimeException( 'The template is a damaged DOCX archive.' );
			}
			$opened = true;
			$parts  = $this->parts( $zip );
			$fields = array();
			$plans  = array();
			foreach ( $parts as $name => $xml ) {
				$plans[ $name ] = $this->plan( $xml, $fields );
			}
			$errors = $this->validate_values( $fields, $values );
			if ( $errors ) {
				return new \WP_Error( 'document_invalid_values', implode( ' ', $errors ) . ' Expected fields: ' . wp_json_encode( (object) $fields ), array( 'fields' => $fields ) );
			}

			$total = 0;
			foreach ( $plans as $name => $plan ) {
				$xml    = $parts[ $name ];
				$filled = $this->render( $xml, $plan, $values, 0, strlen( $xml ) );
				$total += strlen( $filled );
				if ( $total > self::TOTAL_LIMIT ) {
					throw new RuntimeException( 'The filled document exceeds the size limit.' );
				}
				if ( $filled !== $xml ) {
					$this->xml( $filled );
					if ( ! $zip->addFromString( $name, $filled ) ) {
						throw new RuntimeException( 'Could not update the private document.' );
					}
				}
			}
			$closed = @$zip->close();
			$opened = false;
			if ( ! $closed ) {
				throw new RuntimeException( 'Could not save the private document.' );
			}
			$success = true;
			return array(
				'path'            => $path,
				'template_sha256' => hash( 'sha256', $bytes ),
				'values'          => $values,
			);
		} catch ( RuntimeException $error ) {
			return new \WP_Error( 'document_fill_failed', $error->getMessage() );
		} finally {
			if ( $opened ) {
				@$zip->close();
			}
			if ( ! $success ) {
				wp_delete_file( $path );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove this invocation's empty directory.
				@rmdir( $directory );
			}
		}
	}

	/** Validate the package before using any members. Return the document stories to fill. */
	private function parts( ZipArchive $zip ): array {
		if ( $zip->numFiles > 1024 ) {
			throw new RuntimeException( 'The template has too many ZIP entries (maximum 1024).' );
		}
		$entries = array();
		$total   = 0;
		for ( $i = 0; $i < $zip->numFiles; ++$i ) {
			$stat = $zip->statIndex( $i );
			if ( false === $stat || isset( $entries[ strtolower( $stat['name'] ) ] ) || ! empty( $stat['encryption_method'] ) ) {
				throw new RuntimeException( 'The template is a damaged or encrypted DOCX archive.' );
			}
			$total += $stat['size'];
			if ( $total > self::TOTAL_LIMIT || ( preg_match( '/\.(xml|rels)$/i', $stat['name'] ) && $stat['size'] > self::XML_LIMIT ) ) {
				throw new RuntimeException( 'The template exceeds the expanded size limit (32 MiB total, 4 MiB per XML part).' );
			}
			if ( preg_match( '/vbaProject|vbaData/i', $stat['name'] ) ) {
				throw new RuntimeException( 'DOCX templates with macros are not supported.' );
			}
			$entries[ strtolower( $stat['name'] ) ] = $stat;
		}

		$types = $this->xml( $this->member( $zip, $entries['[content_types].xml'] ?? array() ) );
		if ( 'Types' !== $types->documentElement->localName || self::TYPES_NS !== $types->documentElement->namespaceURI || ! isset( $entries['_rels/.rels'] ) ) {
			throw new RuntimeException( 'The template is missing required DOCX package metadata.' );
		}
		$stories = array();
		$main    = 0;
		foreach ( $types->documentElement->childNodes as $type ) {
			if ( ! $type instanceof DOMElement ) {
				continue;
			}
			$mime = $type->getAttribute( 'ContentType' );
			if ( preg_match( '/macroEnabled|vbaProject|vbaData/i', $mime ) ) {
				throw new RuntimeException( 'DOCX templates with macros are not supported.' );
			}
			if ( 'Override' !== $type->localName ) {
				continue;
			}
			$root = match ( $mime ) {
				'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml' => 'document',
				'application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml' => 'hdr',
				'application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml' => 'ftr',
				'application/vnd.openxmlformats-officedocument.wordprocessingml.footnotes+xml' => 'footnotes',
				'application/vnd.openxmlformats-officedocument.wordprocessingml.endnotes+xml' => 'endnotes',
				default => '',
			};
			if ( '' !== $root ) {
				$name = ltrim( $type->getAttribute( 'PartName' ), '/' );
				if ( ! isset( $entries[ strtolower( $name ) ] ) || isset( $stories[ $name ] ) ) {
					throw new RuntimeException( 'The template has a missing or duplicate DOCX part.' );
				}
				$stories[ $name ] = $root;
				$main            += 'document' === $root ? 1 : 0;
			}
		}
		if ( 1 !== $main ) {
			throw new RuntimeException( 'The template must contain one DOCX main document.' );
		}

		$rels    = $this->xml( $this->member( $zip, $entries['_rels/.rels'] ) );
		$targets = array();
		foreach ( $rels->getElementsByTagNameNS( self::RELS_NS, 'Relationship' ) as $rel ) {
			if ( self::MAIN_REL === $rel->getAttribute( 'Type' ) && 'External' !== $rel->getAttribute( 'TargetMode' ) ) {
				$targets[] = $stories[ ltrim( $rel->getAttribute( 'Target' ), '/' ) ] ?? '';
			}
		}
		if ( array( 'document' ) !== $targets ) {
			throw new RuntimeException( 'The template is missing its main document relationship.' );
		}

		$parts = array();
		foreach ( $entries as $stat ) {
			$name = $stat['name'];
			$data = $this->member( $zip, $stat );
			if ( isset( $stories[ $name ] ) || preg_match( '/\.(xml|rels)$/i', $name ) ) {
				$dom = $this->xml( $data );
				if ( isset( $stories[ $name ] ) ) {
					if ( $stories[ $name ] !== $dom->documentElement->localName || self::WORD_NS !== $dom->documentElement->namespaceURI ) {
						throw new RuntimeException( 'The template has an invalid Word document part.' );
					}
					if ( 'document' === $stories[ $name ] && 1 !== $dom->documentElement->getElementsByTagNameNS( self::WORD_NS, 'body' )->length ) {
						throw new RuntimeException( 'The template must contain one document body.' );
					}
					$parts[ $name ] = $data;
				}
			}
		}
		if ( count( $parts ) !== count( $stories ) ) {
			throw new RuntimeException( 'The template has a missing DOCX part.' );
		}
		return $parts;
	}

	/** Read one bounded ZIP member and verify its checksum, including untouched members. */
	private function member( ZipArchive $zip, array $stat ): string {
		$data = $stat ? @$zip->getFromIndex( $stat['index'], $stat['size'] + 1 ) : false;
		if ( false === $data || strlen( $data ) !== $stat['size'] || crc32( $data ) !== $stat['crc'] ) {
			throw new RuntimeException( 'The template contains a missing or damaged ZIP entry.' );
		}
		return $data;
	}

	/** Parse without DTD loading, entity substitution or network access. */
	private function xml( string $xml ): DOMDocument {
		$dom = new DOMDocument();
		if ( '' === $xml || ! $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) || $dom->doctype ) {
			throw new RuntimeException( 'The template contains invalid XML or a prohibited DTD.' );
		}
		return $dom;
	}

	/** Map DOM elements to original byte ranges. Never serialize the DOM. */
	private function ranges( string $xml, DOMDocument $dom ): \SplObjectStorage {
		if ( ! preg_match( '//u', $xml ) || ( $dom->encoding && 'UTF-8' !== strtoupper( $dom->encoding ) ) ) {
			throw new RuntimeException( 'Word document parts must use UTF-8 XML.' );
		}
		$elements = $dom->getElementsByTagName( '*' );
		if ( $elements->length > 60000 ) {
			throw new RuntimeException( 'The template exceeds the Word part complexity limit.' );
		}
		$ranges = new \SplObjectStorage();
		$stack  = array();
		$cursor = 0;
		$index  = 0;
		// XML has already been validated by DOM. Quoted attributes and non-element tokens may contain '>'.
		$pattern = '~<!--.*?-->|<!\[CDATA\[.*?\]\]>|<\?.*?\?>|</?[^<>\s/!?]+(?:[^<>"\x27]++|"[^"]*"|\x27[^\x27]*\x27)*>~s';
		while ( preg_match( $pattern, $xml, $match, PREG_OFFSET_CAPTURE, $cursor ) ) {
			list( $tag, $start ) = $match[0];
			$cursor              = $start + strlen( $tag );
			if ( '!' === $tag[1] || '?' === $tag[1] ) {
				continue;
			}
			if ( '/' === $tag[1] ) {
				$node            = array_pop( $stack );
				$ranges[ $node ] = array( $ranges[ $node ][0], $ranges[ $node ][1], $start, $cursor );
				continue;
			}
			$node = $elements->item( $index++ );
			if ( ! $node || ! preg_match( '~^<' . preg_quote( $node->tagName, '~' ) . '(?=[\s/>])~', $tag ) ) {
				throw new RuntimeException( 'Could not map the Word XML to its original bytes.' );
			}
			$ranges[ $node ] = array( $start, $cursor, $cursor, $cursor );
			if ( ! str_ends_with( $tag, '/>' ) ) {
				$stack[] = $node;
			}
		}
		if ( $stack || $index !== $elements->length ) {
			throw new RuntimeException( 'Could not map the Word XML to its original bytes.' );
		}
		return $ranges;
	}

	/** Collect byte edits, then group them under optional sections and repeated rows. */
	private function plan( string $xml, array &$fields ): array {
		$dom    = $this->xml( $xml );
		$ranges = $this->ranges( $xml, $dom );
		$events = array();
		$rows   = array();
		$marks  = array();
		$edits  = 0;
		foreach ( $dom->getElementsByTagNameNS( self::WORD_NS, 'p' ) as $paragraph ) {
			$row = $paragraph->parentNode;
			while ( $row instanceof DOMElement && ( self::WORD_NS !== $row->namespaceURI || 'tr' !== $row->localName ) ) {
				$row = $row->parentNode;
			}
			foreach ( $this->tokens( $xml, $paragraph, $ranges ) as $token ) {
				$edits += count( $token['edits'] );
				if ( $edits > 10000 ) {
					throw new RuntimeException( 'The template exceeds the field complexity limit.' );
				}
				if ( '' === $token['marker'] ) {
					foreach ( $token['edits'] as $i => $edit ) {
						$events[] = $edit + array(
							'kind' => 0 === $i ? 'text' : 'remove',
							'name' => $token['name'],
						);
					}
					continue;
				}
				$token['paragraph'] = $paragraph;
				if ( $row instanceof DOMElement ) {
					$rows[ $ranges[ $row ][0] ][] = $token + array( 'row' => $row );
				} else {
					$marks[] = $token;
				}
			}
		}
		foreach ( $rows as $markers ) {
			list( $open, $close ) = array_pad( $markers, 2, null );
			if ( 2 === count( $markers ) && '#' === $open['marker'] && '/' === $close['marker'] && $open['name'] === $close['name'] ) {
				list( $start, , , $end ) = $ranges[ $open['row'] ];
				$events[]                = compact( 'start', 'end' ) + array(
					'kind' => 'rows',
					'name' => $open['name'],
				);
				foreach ( array_merge( $open['edits'], $close['edits'] ) as $edit ) {
					$events[] = $edit + array( 'kind' => 'remove' );
				}
			} else {
				$marks = array_merge( $marks, $markers );
			}
		}
		usort( $marks, static fn( $a, $b ) => $a['edits'][0]['start'] <=> $b['edits'][0]['start'] );
		$stack = array();
		foreach ( $marks as $mark ) {
			$p = $mark['paragraph'];
			if ( trim( $p->textContent ) !== '{{' . $mark['marker'] . $mark['name'] . '}}' ) {
				throw new RuntimeException( 'Optional section markers must be alone in their paragraphs.' );
			}
			list( $start, , , $end ) = $ranges[ $p ];
			$events[]                = compact( 'start', 'end' ) + array( 'kind' => 'remove' );
			if ( '#' === $mark['marker'] ) {
				$stack[] = $mark;
				continue;
			}
			$open = array_pop( $stack );
			if ( ! $open || $mark['name'] !== $open['name'] || $p->parentNode !== $open['paragraph']->parentNode ) {
				throw new RuntimeException( 'Optional section markers must be paired in sibling paragraphs.' );
			}
			$start    = $ranges[ $open['paragraph'] ][0];
			$events[] = compact( 'start', 'end' ) + array(
				'kind' => 'optional',
				'name' => $mark['name'],
			);
		}
		if ( $stack ) {
			throw new RuntimeException( 'The template has an unclosed optional section.' );
		}

		usort( $events, static fn( $a, $b ) => $a['start'] === $b['start'] ? $b['end'] <=> $a['end'] : $a['start'] <=> $b['start'] );
		$index = 0;
		return $this->group( $events, $index, strlen( $xml ), $fields, 0 );
	}

	/** Find markers across adjacent text nodes without crossing tabs, breaks or paragraphs. */
	private function tokens( string $xml, DOMElement $paragraph, \SplObjectStorage $ranges ): \Generator {
		$text = '';
		$runs = array();
		foreach ( $paragraph->getElementsByTagName( '*' ) as $node ) {
			if ( self::WORD_NS !== $node->namespaceURI ) {
				continue;
			}
			if ( in_array( $node->localName, array( 'p', 'tab', 'br', 'cr', 'drawing', 'object', 'fldChar', 'instrText', 'sym', 'noBreakHyphen', 'softHyphen' ), true ) ) {
				$text .= "\0";
			}
			if ( 't' !== $node->localName ) {
				continue;
			}
			$ancestor = $node->parentNode;
			while ( $ancestor instanceof DOMElement && ( self::WORD_NS !== $ancestor->namespaceURI || 'p' !== $ancestor->localName ) ) {
				$ancestor = $ancestor->parentNode;
			}
			if ( $ancestor !== $paragraph || '' === $node->textContent ) {
				continue;
			}
			$runs[] = array( strlen( $text ), strlen( $node->textContent ), $node );
			$text  .= $node->textContent;
		}
		// A mistyped field must not reach the reader as template code.
		if ( preg_match( '/.{0,20}(?:\{\{|\}\}).{0,40}/su', (string) preg_replace( self::FIELD, '', $text ), $stray ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Becomes a WP_Error message, not output.
			throw new RuntimeException( sprintf( 'The template has braces that are not a valid field near "%s". Field names use letters, numbers, hyphens and underscores.', trim( str_replace( "\0", ' ', $stray[0] ) ) ) );
		}

		$i      = 0;
		$cursor = 0;
		while ( preg_match( self::FIELD, $text, $match, PREG_OFFSET_CAPTURE, $cursor ) ) {
			list( $literal, $first ) = $match[0];
			$last                    = $first + strlen( $literal );
			$cursor                  = $last;
			$edits                   = array();
			while ( isset( $runs[ $i ] ) && $runs[ $i ][0] + $runs[ $i ][1] <= $first ) {
				++$i;
			}
			for ( $j = $i; isset( $runs[ $j ] ) && $runs[ $j ][0] < $last; ++$j ) {
				list( $offset, $length, $node ) = $runs[ $j ];
				list( , $inner, $outer )        = $ranges[ $node ];
				$raw                            = substr( $xml, $inner, $outer - $inner );
				$from                           = max( 0, $first - $offset );
				$to                             = min( $length, $last - $offset );
				$start                          = $inner + $this->raw_offset( $raw, $from, $node );
				$end                            = $inner + $this->raw_offset( $raw, $to, $node );
				$edge_space                     = ( 0 === $from && $to < $length && ctype_space( $node->textContent[ $to ] ) )
					|| ( $length === $to && $from > 0 && ctype_space( $node->textContent[ $from - 1 ] ) );
				$edits[]                        = compact( 'start', 'end' ) + array(
					'space'      => $inner - 1,
					'prefix'     => '' === (string) $node->prefix ? '' : $node->prefix . ':',
					'preserve'   => $node->hasAttributeNS( 'http://www.w3.org/XML/1998/namespace', 'space' ),
					'edge_space' => $edge_space,
				);
			}
			yield array(
				'name'   => $match[2][0],
				'marker' => $match[1][0],
				'edits'  => $edits,
			);
		}
	}

	/** Convert a decoded text offset back to a raw byte offset, accounting for XML entities. */
	private function raw_offset( string $raw, int $offset, DOMElement $node ): int {
		if ( $raw === $node->textContent ) {
			return $offset;
		}
		if ( str_contains( $raw, '<' ) ) {
			throw new RuntimeException( 'A template field cannot share a text run with XML markup or CDATA.' );
		}
		preg_match_all( '/&[^;]+;|\r\n?/', $raw, $matches, PREG_OFFSET_CAPTURE );
		$delta = 0;
		foreach ( $matches[0] as list( $encoded, $start ) ) {
			if ( $start - $delta >= $offset ) {
				break;
			}
			// DOM handles numeric entities too (including ones PHP's HTML decoder leaves alone).
			$decoded = '&' === $encoded[0] ? $this->xml( '<t>' . $encoded . '</t>' )->documentElement->textContent : "\n";
			$delta  += strlen( $encoded ) - strlen( $decoded );
		}
		return $offset + $delta;
	}

	/** Assemble nested edits and collect the value schema for each scope. */
	private function group( array $events, int &$i, int $end, array &$fields, int $depth ): array {
		if ( $depth > 24 ) {
			throw new RuntimeException( 'The template has too many nested sections.' );
		}
		$plan   = array();
		$cursor = 0;
		while ( isset( $events[ $i ] ) && $events[ $i ]['start'] < $end ) {
			$event = $events[ $i++ ];
			$kind  = $event['kind'];
			if ( $event['start'] < $cursor || $event['end'] > $end ) {
				throw new RuntimeException( 'Template fields and sections must not overlap.' );
			}
			$cursor = $event['end'];
			if ( 'remove' !== $kind ) {
				$name = $event['name'];
				$type = match ( $kind ) {
					'rows' => array(),
					'optional' => 'boolean',
					default => 'text',
				};
				if ( is_array( $type ) || 'optional' === $kind ) {
					$row_fields = array();
					$scope      = & $fields;
					if ( 'rows' === $kind ) {
						$scope = & $row_fields;
					}
					$event['children'] = $this->group( $events, $i, $cursor, $scope, $depth + 1 );
					unset( $scope );
					if ( 'rows' === $kind ) {
						ksort( $row_fields );
						$type = array( 'list_of' => $row_fields );
					}
				}
				if ( isset( $fields[ $name ] ) && $fields[ $name ] !== $type ) {
					throw new RuntimeException( 'The template uses a field with conflicting types or row fields.' );
				}
				$fields[ $name ] = $type;
			}
			$plan[] = $event;
		}
		return $plan;
	}

	/** Require explicit, correctly typed values for all declared template fields. */
	private function validate_values( array $fields, array $values, string $prefix = '' ): array {
		$errors = array();
		if ( array_diff_key( $values, $fields ) ) {
			$errors[] = 'Unknown field(s)' . ( '' === $prefix ? '.' : ' in ' . $prefix . '.' );
		}
		foreach ( $fields as $name => $type ) {
			$path = $prefix . $name;
			if ( ! array_key_exists( $name, $values ) ) {
				$errors[] = 'Missing field: ' . $path . '.';
				continue;
			}
			$value = $values[ $name ];
			if ( is_array( $type ) && is_array( $value ) && array_is_list( $value ) && count( $value ) <= 1000 ) {
				foreach ( $value as $i => $item ) {
					$errors = is_array( $item ) ? array_merge( $errors, $this->validate_values( $type['list_of'], $item, $path . '[' . $i . '].' ) ) : array_merge( $errors, array( 'Expected a row object in ' . $path . '.' ) );
					if ( count( $errors ) >= 20 ) {
						break;
					}
				}
			} elseif ( ! ( ( 'boolean' === $type && is_bool( $value ) ) || ( 'text' === $type && ( is_string( $value ) || is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) && strlen( (string) $value ) <= 65536 && 1 === preg_match( '/\A[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*\z/u', (string) $value ) ) ) ) {
				$errors[] = 'Invalid value for ' . $path . '.';
			}
			if ( count( $errors ) >= 20 ) {
				break;
			}
		}
		return $errors;
	}

	/** Copy untouched bytes and apply edits against the original, never inserted values. */
	private function render( string $xml, array $plan, array $values, int $start, int $end ): string {
		$cursor = $start;
		$output = '';
		foreach ( $plan as $event ) {
			$first = $event['start'];
			$last  = $event['end'];
			$kind  = $event['kind'];
			$value = $values[ $event['name'] ?? '' ] ?? null;
			$text  = 'text' === $kind ? (string) $value : '';
			// Edits can expose existing spaces at the boundary of a run.
			if ( isset( $event['space'] ) && ! $event['preserve'] && $event['space'] >= $cursor && ( ( '' === $text && $event['edge_space'] ) || trim( $text ) !== $text ) ) {
				$output .= substr( $xml, $cursor, $event['space'] - $cursor ) . ' xml:space="preserve"';
				$cursor  = $event['space'];
			}
			$output .= substr( $xml, $cursor, $first - $cursor );
			if ( 'text' === $kind ) {
				// Word shows line breaks and tabs only as elements.
				$text    = (string) preg_replace( '/\r\n?/', "\n", htmlspecialchars( $text, ENT_XML1 | ENT_NOQUOTES, 'UTF-8' ) );
				$resume  = '<' . $event['prefix'] . 't xml:space="preserve">';
				$suspend = '</' . $event['prefix'] . 't><' . $event['prefix'];
				$output .= strtr( $text, array(
					"\n" => $suspend . 'br/>' . $resume,
					"\t" => $suspend . 'tab/>' . $resume,
				) );
			} elseif ( 'optional' === $kind && $value ) {
				$output .= $this->render( $xml, $event['children'], $values, $first, $last );
			} elseif ( 'rows' === $kind ) {
				foreach ( $value as $item ) {
					$output .= $this->render( $xml, $event['children'], $item, $first, $last );
					$this->check_output_size( $output );
				}
			}
			$this->check_output_size( $output );
			$cursor = $last;
		}
		$output .= substr( $xml, $cursor, $end - $cursor );
		$this->check_output_size( $output );
		return $output;
	}

	/** Bound amplification from repeated rows and values. */
	private function check_output_size( string $output ): void {
		if ( strlen( $output ) > self::XML_LIMIT ) {
			throw new RuntimeException( 'The filled document exceeds the 4 MiB limit per Word part.' );
		}
	}
}
