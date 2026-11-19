<?php
/**
 * WikiHiero - A PHP convert from text using "Manual for the encoding of
 * hieroglyphic texts for computer input" syntax to HTML entities (table and
 * images).
 *
 * Copyright (C) 2004 Guillaume Blanchard (Aoineko)
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301, USA.
 * http://www.gnu.org/copyleft/gpl.html
 */

namespace WikiHiero;

use MediaWiki\Config\Config;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\Parser\Parser;

class WikiHiero {
	public const string IMAGE_EXT = 'png';
	public const string IMAGE_PREFIX = 'hiero_';

	private const int CARTOUCHE_WIDTH = 2;
	private const int IMAGE_MARGIN = 1;
	private const int MAX_HEIGHT = 44;
	/** Pixels per em of signs rendered as text. A tall sign is about 1em high. */
	private const int TEXT_SCALE = 34;

	private const string TABLE_START = '<table class="mw-hiero-table">';

	/** Ends of cartouches and serekhs, drawn with CSS */
	private const array CARTOUCHE_ENDS = [
		'Ca1', 'Ca1a', 'Ca2', 'Ca2a', 'Cah1', 'Cah1a', 'Cah2', 'Cah2a', 'Cah3', 'Cah3a',
	];

	private Config $config;

	/** @var string[] */
	private static array $phonemes;
	/** @var string[] */
	private static array $prefabs;
	/** @var array<string, array{0:int,1:int}> */
	private static array $files;
	/**
	 * Signs rendered as text: code => [ code point, xMin, yMin, xMax, yMax, size factor ]
	 * @var array<string, array{0:int,1:int,2:int,3:int,4:int,5?:float}>
	 */
	private static array $unicode;

	public function __construct( ?Config $config = null ) {
		$this->config = $config ?: MediaWikiServices::getInstance()->getMainConfig();
		self::loadData();
	}

	/**
	 * Loads hieroglyph information
	 * @suppress PhanUndeclaredVariable,PhanTypeMismatchPropertyReal Phan doesn't understand require_once
	 */
	private static function loadData(): void {
		// @phan-suppress-next-line PhanRedundantCondition Property may not be initialized yet
		if ( isset( self::$phonemes ) ) {
			return;
		}
		require_once dirname( __DIR__ ) . '/data/tables.php';
		self::$phonemes = $wh_phonemes;
		self::$prefabs = $wh_prefabs;
		self::$files = $wh_files;
		self::$unicode = $wh_unicode;
	}

	/**
	 * Parser callback for <hiero> tag
	 */
	public static function parserHook( ?string $input, array $args, Parser $parser ): string {
		// T388339 - self closed <hiero/> is a no-op, and $input is null
		if ( $input === null ) {
			return '';
		}

		$hiero = new WikiHiero();
		$parser->getOutput()->addModuleStyles( [ 'ext.wikihiero' ] );
		$parser->addTrackingCategory( 'wikihiero-usage-tracking-category' );
		// Strip newlines to avoid breakage in the wiki parser block pass
		return str_replace( "\n", ' ', $hiero->render( $input ) );
	}

	/**
	 * Renders a glyph
	 *
	 * @param string $glyph glyph's code to render
	 * @param int|null $height glyph size in pixels or null to omit
	 * @return string a string to add to the stream
	 */
	private function renderGlyph( string $glyph, $height = null ): string {
		$mirrored = $this->isMirrored( $glyph );
		$glyph = $this->extractCode( $glyph );

		if ( $glyph == '..' ) {
			// Render void block
			return $this->renderVoidBlock( self::MAX_HEIGHT );
		}
		if ( $glyph == '.' ) {
			// Render half-width void block
			return $this->renderVoidBlock( self::MAX_HEIGHT / 2 );
		}

		return $this->renderGlyphImage( $glyph, $height, self::IMAGE_MARGIN, $mirrored );
	}

	/**
	 * Renders a glyph as a Unicode character if possible, otherwise into an <img> tag
	 *
	 * @param string $glyph Glyph to render
	 * @param int|null $height Image height, if null don't set explicitly
	 * @param int|null $margin Margin, if null don't set
	 * @param bool $mirrored Whether to mirror the glyph horizontally
	 * @return string Rendered HTML
	 */
	private function renderGlyphImage( $glyph, $height = null, $margin = null, bool $mirrored = false ) {
		if ( array_key_exists( $glyph, self::$phonemes ) ) {
			$code = self::$phonemes[$glyph];
			$fileName = $code;
			// Don't show image name for cartouches and such
			$title = preg_match( '/^[A-Za-z0-9]+$/', $glyph ) ? "{$code} [{$glyph}]" : $glyph;
		} else {
			$fileName = $title = $glyph;
		}
		$style = $margin === null ? null : "margin: {$margin}px;";
		if ( array_key_exists( $fileName, self::$unicode ) ) {
			return $this->renderSign( $fileName, $height, $style, $mirrored, $title );
		}
		if ( !array_key_exists( $fileName, self::$files ) ) {
			return htmlspecialchars( $glyph );
		}

		// Support skins with night theme.
		$class = 'skin-invert';
		if ( $mirrored ) {
			$class .= ' mw-mirrored';
		}
		$attribs = [
			'class' => $class,
			'style' => $style,
			'src' => $this->getImageUrl( $fileName ),
			'height' => $height,
			'title' => $title,
			'alt' => $glyph,
		];
		return Html::element( 'img', $attribs );
	}

	/**
	 * Renders a glyph as a Unicode character
	 *
	 * The outer span is the box of the sign, see getTextSize(). The inner span is
	 * positioned so that the ink of the character is centered in that box and
	 * fills it in at least one direction.
	 *
	 * @param string $fileName Code of the glyph
	 * @param int|null $height Box height, if null use the natural height
	 * @param string|null $style Additional style for the box
	 * @param bool $mirrored Whether to mirror the glyph horizontally
	 * @param string $title Tooltip
	 * @return string Rendered HTML
	 */
	private function renderSign(
		string $fileName, ?int $height, ?string $style, bool $mirrored, string $title
	): string {
		[ $naturalWidth, $naturalHeight ] = self::getTextSize( $fileName );
		[ $codePoint, $xMin, $yMin, $xMax, $yMax ] = self::$unicode[$fileName];

		$height = max( 1, $height ?? $naturalHeight );
		$width = $naturalWidth * $height / $naturalHeight;
		$inkWidth = max( 1, $xMax - $xMin ) / 1000;
		$inkHeight = max( 1, $yMax - $yMin ) / 1000;
		// Integer font sizes avoid rounding differences of font metrics between browsers
		$fontSize = max( 1, floor( min( $height / $inkHeight, $width / $inkWidth ) ) );
		// The font has ascent 1em and descent 0, so with line-height 1 the baseline is 1em down
		$left = ( $width - $inkWidth * $fontSize ) / 2 - $xMin / 1000 * $fontSize;
		$top = ( $height - $inkHeight * $fontSize ) / 2 - ( 1 - $yMax / 1000 ) * $fontSize;

		$class = 'mw-hiero-sign';
		if ( $mirrored ) {
			$class .= ' mw-mirrored';
		}
		return Html::rawElement(
			'span',
			[
				'class' => $class,
				'style' => 'width: ' . self::formatPx( $width ) . '; height: ' . self::formatPx( $height ) . ';'
					. ( $style === null ? '' : " $style" ),
				'title' => $title,
			],
			Html::element(
				'span',
				[
					'style' => 'font-size: ' . self::formatPx( $fontSize ) . '; left: ' . self::formatPx( $left )
						. '; top: ' . self::formatPx( $top ) . ';',
				],
				mb_chr( $codePoint, 'UTF-8' )
			)
		);
	}

	/**
	 * Gets the natural size of a sign: the ink box of its glyph if it is rendered
	 * as text, otherwise the size of its image
	 *
	 * @param string $code
	 * @return array{0:int,1:int}|null [ width, height ] in pixels, null if the sign is unknown
	 */
	private static function getSize( string $code ): ?array {
		if ( isset( self::$unicode[$code] ) ) {
			return self::getTextSize( $code );
		}
		return self::$files[$code] ?? null;
	}

	/**
	 * @param string $code Code of a sign rendered as text
	 * @return array{0:int,1:int} [ width, height ] in pixels
	 */
	private static function getTextSize( string $code ): array {
		[ , $xMin, $yMin, $xMax, $yMax ] = self::$unicode[$code];
		$scale = self::TEXT_SCALE * ( self::$unicode[$code][5] ?? 1 ) / 1000;
		return [
			max( 1, (int)round( ( $xMax - $xMin ) * $scale ) ),
			max( 1, (int)round( ( $yMax - $yMin ) * $scale ) ),
		];
	}

	/**
	 * Formats a CSS pixel length with at most two decimals
	 */
	private static function formatPx( float $value ): string {
		// Not round(): PHP 8.4 changed its result for values such as -11.134999999999998
		$hundredths = (int)floor( $value * 100 + 0.5 );
		if ( $hundredths === 0 ) {
			return '0';
		}
		$abs = abs( $hundredths );
		$fraction = rtrim( sprintf( '%02d', $abs % 100 ), '0' );
		return ( $hundredths < 0 ? '-' : '' ) . intdiv( $abs, 100 )
			. ( $fraction === '' ? '' : ".$fraction" ) . 'px';
	}

	/**
	 * Returns HTML for a void block
	 */
	private function renderVoidBlock( int $width ): string {
		return Html::rawElement(
			'table',
			[
				'class' => 'mw-hiero-table',
				'style' => "width: {$width}px;",
			],
			'<tr><td>&#160;</td></tr>'
		);
	}

	/**
	 * Returns a table cell with the end of a cartouche or serekh
	 *
	 * The cell takes the height of the row, so the end joins the borders of the middle cell.
	 */
	private function renderCartoucheEnd( string $glyph ): string {
		$code = self::$phonemes[$glyph] ?? $glyph;
		if ( !in_array( $code, self::CARTOUCHE_ENDS, true ) ) {
			return '<td>' . $this->renderGlyph( $glyph ) . '</td>';
		}
		return Html::element( 'td', [
			'class' => "mw-hiero-cartouche-end mw-hiero-cartouche-$code",
			'title' => $glyph,
		] );
	}

	private function getImageUrl( string $fileName ): string {
		$url = self::getImagePath() . self::IMAGE_PREFIX . $fileName . '.' . self::IMAGE_EXT;
		return OutputPage::transformResourcePath( $this->config, $url );
	}

	private function isMirrored( string $glyph ): bool {
		return str_ends_with( $glyph, '\\' );
	}

	/**
	 * Extracts hieroglyph code from glyph, e.g. A1\ --> A1
	 */
	private function extractCode( string $glyph ): string {
		return preg_replace( '/\\\\.*$/', '', $glyph );
	}

	/**
	 * Resize a glyph
	 *
	 * @param string $item glyph code
	 * @param bool $is_cartouche true if glyph is inside a cartouche
	 * @param int $total total size of a group for multi-glyph block
	 * @return int size
	 */
	private function resizeGlyph( $item, $is_cartouche = false, $total = 0 ) {
		$item = $this->extractCode( $item );
		if ( array_key_exists( $item, self::$phonemes ) ) {
			$glyph = self::$phonemes[$item];
		} else {
			$glyph = $item;
		}

		$margin = 2 * self::IMAGE_MARGIN;
		if ( $is_cartouche ) {
			$margin += 2 * self::CARTOUCHE_WIDTH;
		}

		$size = self::getSize( $glyph );
		if ( $size !== null ) {
			$height = $margin + $size[1];
			if ( $total ) {
				if ( $total > self::MAX_HEIGHT ) {
					return intval( $height * self::MAX_HEIGHT / $total ) - $margin;
				} else {
					return $height - $margin;
				}
			} else {
				if ( $height > self::MAX_HEIGHT ) {
					return intval( self::MAX_HEIGHT * self::MAX_HEIGHT / $height ) - $margin;
				} else {
					return $height - $margin;
				}
			}
		}

		return self::MAX_HEIGHT - $margin;
	}

	/**
	 * Render hieroglyph text
	 *
	 * @param string $hiero text to convert
	 * @return string converted code
	 */
	public function render( string $hiero ): string {
		$html = '';

		$tokenizer = new HieroTokenizer( $hiero );
		$blocks = $tokenizer->tokenize();
		$contentHtml = $tableHtml = $tableContentHtml = '';
		$is_cartouche = false;

		// ------------------------------------------------------------------------
		// Loop into all blocks
		foreach ( $blocks as $code ) {
			// simplest case, the block contain only 1 code -> render
			if ( count( $code ) == 1 ) {
				if ( $code[0] == '!' ) {
					// end of line
					$tableHtml = '</tr></table>' . self::TABLE_START . "<tr>\n";
				} elseif ( str_contains( $code[0], '<' ) ) {
					// start cartouche
					$contentHtml .= $this->renderCartoucheEnd( $code[0] );
					$is_cartouche = true;
					$contentHtml .= '<td class="mw-hiero-cartouche">' . self::TABLE_START . '<tr>';

				} elseif ( str_contains( $code[0], '>' ) ) {
					// end cartouche
					$contentHtml .= '</tr></table></td>';
					$is_cartouche = false;
					$contentHtml .= $this->renderCartoucheEnd( $code[0] );

				} elseif ( $code[0] != '' ) {
					// assume it's a glyph or '..' or '.'
					$contentHtml .= '<td>' . $this->renderGlyph(
						$code[0],
						$this->resizeGlyph( $code[0], $is_cartouche )
					) . '</td>';
				}

			// block contains more than 1 glyph
			} else {
				// convert all codes into '&' to test prefabs glyph
				$prefabs = '';
				foreach ( $code as $t ) {
					if ( preg_match( '/[*:!()]/', $t[0] ) ) {
						$prefabs .= '&';
					} else {
						$prefabs .= $t;
					}
				}

				// test if block exists in the prefabs list
				if ( in_array( $prefabs, self::$prefabs, true ) ) {
					$contentHtml .= '<td>' . $this->renderGlyph(
						$prefabs,
						$this->resizeGlyph( $prefabs, $is_cartouche )
					) . '</td>';

				// block must be manually computed
				} else {
					// get block total height
					$line_max = 0;
					$total    = 0;
					$height   = 0;

					foreach ( $code as $t ) {
						if ( $t == ':' ) {
							if ( $height > $line_max ) {
								$line_max = $height;
							}
							$total += $line_max;
							$line_max = 0;

						} elseif ( $t == '*' ) {
							if ( $height > $line_max ) {
								$line_max = $height;
							}
						} else {
							if ( array_key_exists( $t, self::$phonemes ) ) {
								$glyph = self::$phonemes[$t];
							} else {
								$glyph = $t;
							}
							$size = self::getSize( $glyph );
							if ( $size !== null ) {
								$height = 2 + $size[1];
							}
						}
					}

					if ( $height > $line_max ) {
						$line_max = $height;
					}

					$total += $line_max;

					// render all glyph into the block
					$block = '';
					foreach ( $code as $t ) {
						if ( $t == ':' ) {
							$block .= '<br />';

						} elseif ( $t == '*' ) {
							$block .= ' ';

						} else {
							// resize the glyph according to the block total height
							$block .= $this->renderGlyph(
								$t,
								$this->resizeGlyph( $t, $is_cartouche, $total )
							);
						}
					}

					$contentHtml .= '<td>' . $block . '</td>';
				}
				$contentHtml .= "\n";
			}

			if ( strlen( $contentHtml ) > 0 ) {
				$tableContentHtml .= $tableHtml . $contentHtml;
				$contentHtml = $tableHtml = '';
			}
		}

		if ( strlen( $tableContentHtml ) > 0 ) {
			$html .= self::TABLE_START . "<tr>\n" . $tableContentHtml . '</tr></table>';
		}

		return Html::rawElement(
			'table',
			[
				'class' => 'mw-hiero-table mw-hiero-outer',
				'dir' => 'ltr',
			],
			"<tr><td>\n$html\n</td></tr>"
		);
	}

	/**
	 * Returns all signs, rendered as text or as images
	 *
	 * @return array<string, array{0:int,1:int}> code => [ width, height ]
	 */
	public function getFiles(): array {
		$sizes = self::$files;
		foreach ( self::$unicode as $code => $unused ) {
			$sizes[$code] = self::getTextSize( (string)$code );
		}
		return $sizes;
	}

	/**
	 * @return string URL of images directory
	 */
	public static function getImagePath(): string {
		global $wgExtensionAssetsPath;
		return "$wgExtensionAssetsPath/wikihiero/img/";
	}

	/**
	 * Get glyph code from file name
	 *
	 * @return string converted code
	 */
	public static function getCode( string $file ): string {
		return substr( $file, strlen( self::IMAGE_PREFIX ), -( 1 + strlen( self::IMAGE_EXT ) ) );
	}
}
