<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the wizard's knowledge sections into a PDF — the format the iVoz
 * onboarding step-2 upload and its vector store expect.
 *
 * Uses a vendored FPDF (includes/lib/fpdf.php) when present; otherwise a small
 * built-in writer (Helvetica, word-wrap, pagination). Text-extraction quality
 * is what matters here, not typography.
 *
 * $sections: [ ['heading' => string, 'body' => string], ... ]
 */
class Ivoz_Knowledge_PDF {

	const W = 612;   // pt (US Letter)
	const H = 792;
	const M = 54;    // margin

	public static function build( array $sections ) {
		$fpdf = IVOZ_VA_DIR . 'includes/lib/fpdf.php';
		if ( is_readable( $fpdf ) ) {
			$out = self::build_fpdf( $fpdf, $sections );
			if ( $out ) {
				return $out;
			}
		}
		return self::build_min( $sections );
	}

	/* ------------------------------------------------------------------ */
	/* FPDF path                                                          */
	/* ------------------------------------------------------------------ */

	private static function build_fpdf( $fpdf_path, array $sections ) {
		try {
			require_once $fpdf_path;
			if ( ! class_exists( 'FPDF' ) ) {
				return '';
			}
			$pdf = new FPDF( 'P', 'pt', array( self::W, self::H ) );
			$pdf->SetMargins( self::M, self::M, self::M );
			$pdf->SetAutoPageBreak( true, self::M );
			$pdf->AddPage();
			foreach ( $sections as $s ) {
				$heading = isset( $s['heading'] ) ? trim( (string) $s['heading'] ) : '';
				$bodytxt = isset( $s['body'] ) ? (string) $s['body'] : '';
				if ( '' !== $heading ) {
					$pdf->Ln( 6 );
					$pdf->SetFont( 'Helvetica', 'B', 13 );
					$pdf->MultiCell( 0, 16, self::latin1( $heading ) );
				}
				if ( '' !== trim( $bodytxt ) ) {
					$pdf->SetFont( 'Helvetica', '', 10 );
					$pdf->MultiCell( 0, 14, self::latin1( $bodytxt ) );
				}
			}
			return (string) $pdf->Output( 'S' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	private static function latin1( $s ) {
		$s = (string) $s;
		if ( function_exists( 'iconv' ) ) {
			$c = @iconv( 'UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $s );
			if ( false !== $c ) {
				return $c;
			}
		}
		return preg_replace( '/[^\x09\x0A\x0D\x20-\xFF]/', '', $s );
	}

	/* ------------------------------------------------------------------ */
	/* Built-in minimal writer                                            */
	/* ------------------------------------------------------------------ */

	private static function ascii( $s ) {
		$s = (string) $s;
		if ( function_exists( 'iconv' ) ) {
			$c = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $s );
			if ( false !== $c ) {
				$s = $c;
			}
		}
		return preg_replace( '/[^\x09\x0A\x0D\x20-\x7E]/', '', $s );
	}

	private static function esc( $s ) {
		return str_replace( array( '\\', '(', ')', "\r" ), array( '\\\\', '\\(', '\\)', '' ), $s );
	}

	private static function wrap( $text, $cpl ) {
		$out = array();
		foreach ( preg_split( "/\r\n|\r|\n/", (string) $text ) as $para ) {
			$para = rtrim( $para );
			if ( '' === trim( $para ) ) {
				$out[] = '';
				continue;
			}
			$line = '';
			foreach ( preg_split( '/\s+/', trim( $para ) ) as $word ) {
				if ( strlen( $word ) > $cpl ) {
					if ( '' !== $line ) {
						$out[] = $line;
						$line = '';
					}
					foreach ( str_split( $word, $cpl ) as $chunk ) {
						$out[] = $chunk;
					}
					continue;
				}
				$try = '' === $line ? $word : $line . ' ' . $word;
				if ( strlen( $try ) > $cpl ) {
					$out[] = $line;
					$line  = $word;
				} else {
					$line = $try;
				}
			}
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	private static function build_min( array $sections ) {
		$body_size = 10;
		$head_size = 14;
		$leading   = 14;
		$cpl_body  = 95;
		$cpl_head  = 66;
		$top       = self::H - self::M;
		$bottom    = self::M;

		$pages = array();
		$cur   = array();
		$y     = $top;

		$emit = function ( $size, $text ) use ( &$pages, &$cur, &$y, $leading, $bottom, $top ) {
			if ( $y - $leading < $bottom ) {
				$pages[] = $cur;
				$cur     = array();
				$y       = $top;
			}
			$cur[] = array( $size, $text, $y );
			$y    -= $leading;
		};

		foreach ( $sections as $s ) {
			$heading = isset( $s['heading'] ) ? self::ascii( trim( (string) $s['heading'] ) ) : '';
			$bodytxt = isset( $s['body'] ) ? self::ascii( (string) $s['body'] ) : '';
			if ( '' !== $heading ) {
				$emit( 0, '' );
				foreach ( self::wrap( $heading, $cpl_head ) as $ln ) {
					$emit( $head_size, $ln );
				}
			}
			foreach ( self::wrap( $bodytxt, $cpl_body ) as $ln ) {
				$emit( $body_size, $ln );
			}
		}
		if ( $cur ) {
			$pages[] = $cur;
		}
		if ( ! $pages ) {
			$pages[] = array( array( $body_size, 'Knowledge base', $top ) );
		}

		$streams = array();
		foreach ( $pages as $lines ) {
			$c    = "BT\n/F1 {$body_size} Tf\n";
			$last = $body_size;
			foreach ( $lines as $l ) {
				list( $size, $text, $ly ) = $l;
				if ( '' === $text ) {
					continue;
				}
				if ( $size > 0 && $size !== $last ) {
					$c   .= "/F1 {$size} Tf\n";
					$last = $size;
				}
				$m  = self::M;
				$c .= "1 0 0 1 {$m} {$ly} Tm (" . self::esc( $text ) . ") Tj\n";
			}
			$c        .= 'ET';
			$streams[] = $c;
		}

		$n   = count( $streams );
		$obj = array();
		$obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$kids   = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$kids[] = ( 4 + 2 * $i ) . ' 0 R';
		}
		$obj[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . "] /Count {$n} >>";
		$obj[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		for ( $i = 0; $i < $n; $i++ ) {
			$pid = 4 + 2 * $i;
			$cid = 5 + 2 * $i;
			$obj[ $pid ] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] '
				. '/Resources << /Font << /F1 3 0 R >> >> /Contents ' . $cid . ' 0 R >>';
			$stream      = $streams[ $i ];
			$obj[ $cid ] = '<< /Length ' . strlen( $stream ) . " >>\nstream\n" . $stream . "\nendstream";
		}
		ksort( $obj );

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $obj as $id => $content ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= "{$id} 0 obj\n{$content}\nendobj\n";
		}
		$xref_pos = strlen( $pdf );
		$size     = count( $obj ) + 1;
		$pdf     .= "xref\n0 {$size}\n0000000000 65535 f \n";
		for ( $id = 1; $id < $size; $id++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $id ] );
		}
		$pdf .= "trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref_pos}\n%%EOF";

		return $pdf;
	}
}
