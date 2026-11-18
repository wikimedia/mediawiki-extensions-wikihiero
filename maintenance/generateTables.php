<?php

/**
 * This maintenance script regenerates data tables used for
 * hieroglyphics rendering.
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

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Utils\GitInfo;
use WikiHiero\WikiHiero;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Signs that have a Unicode equivalent are rendered as text with the Noto Sans
 * Egyptian Hieroglyphs font, so this script deletes their images. Their size comes
 * from the font. To show such a sign as an image again, restore its image from git
 * history and remove it from the Unicode mapping.
 */
class GenerateTables extends Maintenance {

	/** Foreign resource, see lib/foreign-resources.yaml */
	private const FONT = 'lib/noto-sans-egyptian-hieroglyphs/NotoSansEgyptianHieroglyphs-Regular.ttf';

	/**
	 * WikiHiero codes whose Unicode name does not follow from the code.
	 * null means that Unicode has no equivalent, so the image is kept.
	 * Source: https://en.wiktionary.org/wiki/User:Vorziblix/Mismatches_between_WikiHiero,_Hieroglyphica,_and_Unicode
	 */
	private const UNICODE_OVERRIDES = [
		// Different code.
		'Aa40' => 'M001A', 'F37B' => 'F037A', 'F51B' => 'F051C', 'G7AA' => 'G007B',
		'O29V' => 'O029A', 'V10A' => 'V011A', 'V11A' => 'V011B', 'Y1V' => 'Y001A',
		// Prefabricated groups that Unicode encodes as one sign.
		'D&t&N17' => 'I011A', 'nswt&bity' => 'L002A',
		// Same code, different sign.
		'F51A' => null, 'L3' => null,
		// Not in Unicode, or the match is uncertain.
		'A21A' => null, 'Aa41' => null, 'M43A' => null,
		// Variants that would share one character with another sign.
		'N33B' => null, 'N33C' => null, 'N35B' => null,
		// Strokes, which the text stroke makes too heavy or the font draws too thin.
		'Z1' => null, 'Z1s' => null, 'Z2' => null, 'Z2s' => null, 'Z2ss' => null, 'Z3' => null,
		'Z3A' => null, 'Z3as' => null, 'Z4' => null, 'Z4B' => null, 'Z91' => null, 'Z92' => null,
		'Z93' => null, 'Z94' => null,
	];

	/** Small variants of a sign: code => Unicode name of the sign */
	private const SMALL_VARIANTS = [
		'A1s' => 'A001', 'A2s' => 'A002', 'A40s' => 'A040', 'B1s' => 'B001', 'D58s' => 'D058',
		'F31s' => 'F031', 'G1s' => 'G001', 'G5s' => 'G005', 'G17s' => 'G017', 'G43s' => 'G043',
		'I1S' => 'I001', 'M12s' => 'M012', 'M17s' => 'M017', 'M23s' => 'M023', 'S29s' => 'S029',
		'U35s' => 'U035', 'W19s' => 'W019',
	];

	/** Size of a small variant relative to its sign, as in their old images (27px and 38px high) */
	private const SMALL_SIZE = 0.71;

	/** Unicode block "Egyptian Hieroglyphs" */
	private const FIRST_CODE_POINT = 0x13000;
	private const LAST_CODE_POINT = 0x1342F;

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Generate tables with hieroglyph information, '
			. 'and delete the images of signs that are rendered as Unicode text' );
		$this->requireExtension( 'WikiHiero' );

		$this->moreTables = str_replace( "\r", '', $this->moreTables );
	}

	public function execute() {
		$root = dirname( __DIR__ );
		$repo = new GitInfo( $root );
		$gitVersion = $repo->getHeadSHA1() ?: '<unknown revision>';
		$imgDir = "$root/img/";
		$tablesFile = "$root/data/tables.php";

		// All signs: the ones with an image, and the ones that a previous run rendered as text
		$sizes = [];
		foreach ( $this->listFiles( $imgDir ) as $file ) {
			[ $width, $height ] = getimagesize( $imgDir . $file );
			$sizes[WikiHiero::getCode( $file )] = [ $width, $height ];
		}
		$codes = array_map( 'strval', array_keys( $sizes + $this->readUnicodeTable( $tablesFile ) ) );
		usort( $codes, static fn ( $a, $b ) => strnatcasecmp( self::getFileName( $a ), self::getFileName( $b ) ) );

		$bounds = $this->readGlyphBounds( "$root/" . self::FONT );
		$unicode = [];
		foreach ( $codes as $code ) {
			$codePoint = $this->getCodePoint( $code );
			if ( $codePoint !== null && isset( $bounds[$codePoint] ) ) {
				$unicode[$code] = [ $codePoint, ...$bounds[$codePoint] ];
				if ( isset( self::SMALL_VARIANTS[$code] ) ) {
					$unicode[$code][] = self::SMALL_SIZE;
				}
			} elseif ( !isset( $sizes[$code] ) ) {
				$this->fatalError( "$code is not in the font and has no image. "
					. 'Restore img/' . self::getFileName( $code ) . " from git history.\n" );
			}
		}

		$wh_prefabs = "\$wh_prefabs = [\n";
		$wh_files   = "\$wh_files   = [\n";
		$wh_unicode = "// Signs rendered as text: code => [ code point, xMin, yMin, xMax, yMax, size factor ]\n"
			. "// The bounds are the ink box of the glyph in 1/1000 em, measured up from the baseline.\n"
			. "// The size factor is only set for small variants, it defaults to 1.\n"
			. "\$wh_unicode = [\n";
		foreach ( $codes as $code ) {
			if ( str_contains( $code, '&' ) ) {
				$wh_prefabs .= "\t\"$code\",\n";
			}
			if ( isset( $unicode[$code] ) ) {
				$wh_unicode .= "\t\"$code\" => [ " . sprintf( '0x%X', $unicode[$code][0] ) . ', '
					. implode( ', ', array_slice( $unicode[$code], 1 ) ) . " ],\n";
			} else {
				[ $width, $height ] = $sizes[$code];
				$wh_files .= "\t\"$code\" => [ $width, $height ],\n";
			}
		}
		$wh_prefabs .= "];";
		$wh_files .= "];";
		$wh_unicode .= "];";

		$file = fopen( $tablesFile, 'w+' );
		fwrite( $file, "<?php\n\n" );
		fwrite( $file, "// File created by generateTables.php version $gitVersion\n" );
		fwrite( $file, '// on ' . date( 'Y-m-d \a\t H:i' ) . "\n\n" );
		fwrite( $file, "$wh_prefabs\n\n$wh_files\n\n$wh_unicode\n\n{$this->moreTables}\n" );
		fclose( $file );

		$deleted = 0;
		foreach ( $unicode as $code => $unused ) {
			$path = $imgDir . self::getFileName( $code );
			if ( is_file( $path ) ) {
				unlink( $path );
				$deleted++;
			}
		}
		$this->output( count( $codes ) . ' signs, ' . count( $unicode )
			. " rendered as text, $deleted images deleted\n" );
	}

	private static function getFileName( string $code ): string {
		return WikiHiero::IMAGE_PREFIX . $code . '.' . WikiHiero::IMAGE_EXT;
	}

	/**
	 * Reads $wh_unicode from the current tables
	 *
	 * @param string $path
	 * @return array<string,array>
	 */
	private function readUnicodeTable( string $path ): array {
		if ( !is_file( $path ) ) {
			return [];
		}
		// Set by the required file
		$wh_unicode = [];
		require $path;
		return $wh_unicode;
	}

	/**
	 * Gets the Unicode code point of a WikiHiero code, if there is one
	 */
	private function getCodePoint( string $code ): ?int {
		if ( array_key_exists( $code, self::UNICODE_OVERRIDES ) ) {
			$name = self::UNICODE_OVERRIDES[$code];
		} elseif ( isset( self::SMALL_VARIANTS[$code] ) ) {
			$name = self::SMALL_VARIANTS[$code];
		} elseif ( preg_match( '/^(Aa|NL|NU|[A-Z])(\d+)([A-Z]*)$/', $code, $m ) ) {
			$name = strtoupper( $m[1] ) . str_pad( $m[2], 3, '0', STR_PAD_LEFT ) . $m[3];
		} else {
			return null;
		}
		if ( $name === null ) {
			return null;
		}
		$codePoint = IntlChar::charFromName( "EGYPTIAN HIEROGLYPH $name" );
		if ( $codePoint === null || $codePoint < self::FIRST_CODE_POINT || $codePoint > self::LAST_CODE_POINT ) {
			if ( array_key_exists( $code, self::UNICODE_OVERRIDES ) || isset( self::SMALL_VARIANTS[$code] ) ) {
				$this->fatalError( "Override for $code names unknown character $name\n" );
			}
			return null;
		}
		return $codePoint;
	}

	/**
	 * Reads the ink boxes of the Egyptian hieroglyphs in a TrueType font
	 *
	 * @param string $path
	 * @return array<int,int[]> Code point => [ xMin, yMin, xMax, yMax ] in 1/1000 em
	 */
	private function readGlyphBounds( string $path ): array {
		$data = file_get_contents( $path );
		if ( $data === false ) {
			$this->fatalError( "Cannot read $path\n" );
		}
		$uint16 = static fn ( int $offset ): int => unpack( 'n', $data, $offset )[1];
		$uint32 = static fn ( int $offset ): int => unpack( 'N', $data, $offset )[1];
		$int16 = static fn ( int $offset ): int => ( $uint16( $offset ) ^ 0x8000 ) - 0x8000;

		$tables = [];
		for ( $i = 0; $i < $uint16( 4 ); $i++ ) {
			$record = 12 + 16 * $i;
			$tables[substr( $data, $record, 4 )] = $uint32( $record + 8 );
		}
		foreach ( [ 'head', 'maxp', 'loca', 'glyf', 'cmap' ] as $tag ) {
			if ( !isset( $tables[$tag] ) ) {
				$this->fatalError( "$path is not a TrueType font, it has no $tag table\n" );
			}
		}
		$unitsPerEm = $uint16( $tables['head'] + 18 );
		$longLoca = $int16( $tables['head'] + 50 ) === 1;
		$numGlyphs = $uint16( $tables['maxp'] + 4 );

		// The header of each glyph holds its bounding box
		$glyphBounds = static function ( int $glyph ) use (
			$uint16, $uint32, $int16, $tables, $longLoca, $numGlyphs, $unitsPerEm
		): ?array {
			if ( $glyph >= $numGlyphs ) {
				return null;
			}
			if ( $longLoca ) {
				$start = $uint32( $tables['loca'] + 4 * $glyph );
				$end = $uint32( $tables['loca'] + 4 * $glyph + 4 );
			} else {
				$start = 2 * $uint16( $tables['loca'] + 2 * $glyph );
				$end = 2 * $uint16( $tables['loca'] + 2 * $glyph + 2 );
			}
			if ( $end <= $start ) {
				// No outline
				return null;
			}
			$offset = $tables['glyf'] + $start;
			return array_map(
				static fn ( int $offset ): int => (int)round( $int16( $offset ) * 1000 / $unitsPerEm ),
				[ $offset + 2, $offset + 4, $offset + 6, $offset + 8 ]
			);
		};

		// Character to glyph mapping, format 12 covers code points outside the BMP
		$subtable = null;
		for ( $i = 0; $i < $uint16( $tables['cmap'] + 2 ); $i++ ) {
			$offset = $tables['cmap'] + $uint32( $tables['cmap'] + 4 + 8 * $i + 4 );
			if ( $uint16( $offset ) === 12 ) {
				$subtable = $offset;
				break;
			}
		}
		if ( $subtable === null ) {
			$this->fatalError( "$path has no character map for code points outside the BMP\n" );
		}

		$bounds = [];
		for ( $i = 0; $i < $uint32( $subtable + 12 ); $i++ ) {
			$group = $subtable + 16 + 12 * $i;
			$first = $uint32( $group );
			$firstGlyph = $uint32( $group + 8 );
			$last = min( $uint32( $group + 4 ), self::LAST_CODE_POINT );
			for ( $codePoint = max( $first, self::FIRST_CODE_POINT ); $codePoint <= $last; $codePoint++ ) {
				$box = $glyphBounds( $firstGlyph + $codePoint - $first );
				if ( $box !== null ) {
					$bounds[$codePoint] = $box;
				}
			}
		}
		return $bounds;
	}

	/**
	 * @param string $dir
	 * @return string[] List of image files
	 */
	private function listFiles( $dir ) {
		$files = [];
		if ( is_dir( $dir ) ) {
			$dh = opendir( $dir );
			if ( $dh ) {
				// phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				while ( ( $file = readdir( $dh ) ) !== false ) {
					if ( stristr( $file, WikiHiero::IMAGE_EXT ) ) {
						$files[] = $file;
					}
				}
				closedir( $dh );
			}
		} else {
			$this->fatalError( "Images directory $dir not found!\n" );
		}

		natcasesort( $files );
		return $files;
	}

	/** @var string */
	private $moreTables = '
$wh_phonemes	=	[ // phoneme -> Gardiner code conversion table
	"mSa"	=>	"A12",
	"xr"	=>	"A15",
	"Xrd"	=>	"A17",
	"sr"	=>	"A21",
	"mniw"	=>	"A33",
	"qiz"	=>	"A38",
	"iry"	=>	"A47",
	"Sps"	=>	"A50",
	"Spsi"	=>	"A51",
/*
	"x"	=>	"J1",
	"mAa"	=>	"J11",
	"gs"	=>	"J13",
	"im"	=>	"J13",
	"M"	=>	"J15",
	"sA"	=>	"J17",
	"apr"	=>	"J20",
	"wDa"	=>	"J21",
	"nD"	=>	"J27",
	"qd"	=>	"J28",
	"Xkr"	=>	"J30",
	"Hp"	=>	"J5",
	"qn"	=>	"J8",
*/
	"x"	=>	"Aa1",
	"mAa"	=>	"Aa11",
	"gs"	=>	"Aa13",
	"im"	=>	"Aa13",
	"M"	=>	"Aa15",
	"sA"	=>	"Aa17",
	"apr"	=>	"Aa20",
	"wDa"	=>	"Aa21",
	"nD"	=>	"Aa27",
	"qd"	=>	"Aa28",
	"Xkr"	=>	"Aa30",
	"Hp"	=>	"Aa5",
	"qn"	=>	"Aa8",

	"msi"	=>	"B3",
	"mAat"	=>	"C10",
	"HH"	=>	"C11",
	"DHwty"	=>	"C3",
	"Xnmw"	=>	"C4",
	"inpw"	=>	"C6",
	"stX"	=>	"C7",
	"mnw"	=>	"C8",
	"tp"	=>	"D1",
	"wDAt"	=>	"D10",
	"R"	=>	"D153",
	"fnD"	=>	"D19",
	"Hr"	=>	"D2",
	"r"	=>	"D21",
	"rA"	=>	"D21",
	"spt"	=>	"D24",
	"spty"	=>	"D25",
	"mnD"	=>	"D27",
	"kA"	=>	"D28",
	"Sny"	=>	"D3",
	"aHA"	=>	"D34",
	"a"	=>	"D36",
	"ir"	=>	"D4",
	"Dsr"	=>	"D45",
	"d"	=>	"D46",
	"Dba"	=>	"D50",
	"mt"	=>	"D52",
	"gH"	=>	"D56",
	"gHs"	=>	"D56",
	"rd"	=>	"D56",
	"sbq"	=>	"D56",
	"b"	=>	"D58",
	"ab"	=>	"D59",
	"wab"	=>	"D60",
	"sAH"	=>	"D61",
	"rmi"	=>	"D9",
	"zAb"	=>	"E17",
	"mAi"	=>	"E22",
	"l"	=>	"E23",
	"rw"	=>	"E23",
	"Aby"	=>	"E24",
	"wn"	=>	"E34",
	"zzmt"	=>	"E6",
	"wsr"	=>	"F12",
	"wp"	=>	"F13",
	"db"	=>	"F16",
	"Hw"	=>	"F18",
	"bH"	=>	"F18",
	"ns"	=>	"F20",
	"DrD"	=>	"F21",
	"idn"	=>	"F21",
	"msDr"	=>	"F21",
	"sDm"	=>	"F21",
	"kfA"	=>	"F22",
	"pH"	=>	"F22",
	"xpS"	=>	"F23",
	"wHm"	=>	"F25",
	"Xn"	=>	"F26",
	"sti"	=>	"F29",
	"Sd"	=>	"F30",
	"ms"	=>	"F31",
	"X"	=>	"F32",
	"sd"	=>	"F33",
	"ib"	=>	"F34",
	"nfr"	=>	"F35",
	"zmA"	=>	"F36",
	"imAx"	=>	"F39",
	"HAt"	=>	"F4",
	"Aw"	=>	"F40",
	"spr"	=>	"F42",
	"isw"	=>	"F44",
	"iwa"	=>	"F44",
	"pXr"	=>	"F46",
	"qAb"	=>	"F46",
	"SsA"	=>	"F5",
	"A"	=>	"G1",
	"mwt"	=>	"G14",
	"nbty"	=>	"G16",
	"m"	=>	"G17",
	"mm"	=>	"G18",
	"AA"	=>	"G2",
	"nH"	=>	"G21",
	"Db"	=>	"G22",
	"rxyt"	=>	"G23",
	"Ax"	=>	"G25",
	"dSr"	=>	"G27",
	"gm"	=>	"G28",
	"bA"	=>	"G29",
	"baHi"	=>	"G32",
	"aq"	=>	"G35",
	"wr"	=>	"G36",
	"nDs"	=>	"G37",
	"gb"	=>	"G38",
	"zA"	=>	"G39",
	"tyw"	=>	"G4",
	"pA"	=>	"G40",
	"xn"	=>	"G41",
	"wSA"	=>	"G42",
	"w"	=>	"G43",
	"ww"	=>	"G44",
	"mAw"	=>	"G46",
	"TA"	=>	"G47",
	"snD"	=>	"G54",
	"pq"	=>	"H2",
	"wSm"	=>	"H2",
	"pAq"	=>	"H3",
	"nr"	=>	"H4",
	"Sw"	=>	"H6",
	"aSA"	=>	"I1",
	"D"	=>	"I10",
	"DD"	=>	"I11",
	"Styw"	=>	"I2",
	"mzH"	=>	"I3",
	"sbk"	=>	"I4",
	"sAq"	=>	"I5",
	"km"	=>	"I6",
	"Hfn"	=>	"I8",
	"f"	=>	"I9",
	"in"	=>	"K1",
	"ad"	=>	"K3",
	"XA"	=>	"K4",
	"bz"	=>	"K5",
	"nSmt"	=>	"K6",
	"xpr"	=>	"L1",
	"bit"	=>	"L2",
	"srqt"	=>	"L7",
	"iAm"	=>	"M1",
	"wdn"	=>	"M11",
	"xA"	=>	"M12",
	"1000"	=>	"M12",
	"wAD"	=>	"M13",
	"HA"	=>	"M16",
	"i"	=>	"M17",
	"ii"	=>	"M18",
	"Hn"	=>	"M2",
	"sxt"	=>	"M20",
	"sm"	=>	"M21",
	"nn"	=>	"M22A",
	"sw"	=>	"M23",
	"rsw"	=>	"M24",
	"Sma"	=>	"M26",
	"nDm"	=>	"M29",
	"xt"	=>	"M3",
	"bnr"	=>	"M30",
	"bdt"	=>	"M34",
	"Dr"	=>	"M36",
	"rnp"	=>	"M4",
	"iz"	=>	"M40",
	"tr"	=>	"M6",
	"SA"	=>	"M8",
	"zSn"	=>	"M9",
	"pt"	=>	"N1",
	"Abd"	=>	"N11",
	"iaH"	=>	"N11",
	"dwA"	=>	"N14",
	"sbA"	=>	"N14",
	"dwAt"	=>	"N15",
	"tA"	=>	"N16",
	"iw"	=>	"N18",
	"wDb"	=>	"N20",
	"spAt"	=>	"N24",
	"xAst"	=>	"N25",
	"Dw"	=>	"N26",
	"Axt"	=>	"N27",
	"xa"	=>	"N28",
	"q"	=>	"N29",
	"iAt"	=>	"N30",
	"n"	=>	"N35",
	"mw"	=>	"N35A",
	"S"	=>	"N37",
	"iAdt"	=>	"N4",
	"idt"	=>	"N4",
	"Sm"	=>	"N40",
	"id"	=>	"N41",
	"hrw"	=>	"N5",
	"ra"	=>	"N5",
	"zw"	=>	"N5",
	"Hnmmt"	=>	"N8",
	"pzD"	=>	"N9",
	"pr"	=>	"O1",
	"aH"	=>	"O11",
	"wsxt"	=>	"O15",
	"kAr"	=>	"O18",
	"zH"	=>	"O22",
	"txn"	=>	"O25",
	"iwn"	=>	"O28",
	"aA"	=>	"O29",
	"zxnt"	=>	"O30",
	"z"	=>	"O34",
	"zb"	=>	"O35",
	"inb"	=>	"O36",
	"qnbt"	=>	"O38A",
	"h"	=>	"O4",
	"Szp"	=>	"O42",
	"ipt"	=>	"O45",
	"nxn"	=>	"O47",
	"niwt"	=>	"O49",
	"zp"	=>	"O50",
	"Snwt"	=>	"O51",
	"Hwt"	=>	"O6",
	"wHa"	=>	"P4",
	"TAw"	=>	"P5",
	"nfw"	=>	"P5",
	"aHa"	=>	"P6",
	"xrw"	=>	"P8",
	"st"	=>	"Q1",
	"wz"	=>	"Q2",
	"p"	=>	"Q3",
	"qrsw"	=>	"Q6",
	"xAt"	=>	"R1",
	"xAwt"	=>	"R1",
	"Dd"	=>	"R11",
	"dd"	=>	"R11",
	"imnt"	=>	"R14",
	"iAb"	=>	"R15",
	"wx"	=>	"R16",
	"xm"	=>	"R22",
	"Htp"	=>	"R4",
	"kAp"	=>	"R5",
	"kp"	=>	"R5",
	"snTr"	=>	"R7",
	"nTr"	=>	"R8",
	"nTrw"	=>	"R8A",
	"bd"	=>	"R9",
	"HDt"	=>	"S1",
	"mDH"	=>	"S10",
	"wsx"	=>	"S11",
	"nbw"	=>	"S12",
	"THn"	=>	"S15",
	"tHn"	=>	"S15",
	"mnit"	=>	"S18",
	"sDAw"	=>	"S19",
	"xtm"	=>	"S20",
	"sT"	=>	"S22",
	"dmD"	=>	"S23",
	"Tz"	=>	"S24",
	"Sndyt"	=>	"S26",
	"mnxt"	=>	"S27",
	"s"	=>	"S29",
	"N"	=>	"S3",
	"dSrt"	=>	"S3",
	"sf"	=>	"S30",
	"siA"	=>	"S32",
	"Tb"	=>	"S33",
	"anx"	=>	"S34",
	"Swt"	=>	"S35",
	"xw"	=>	"S37",
	"HqA"	=>	"S38",
	"awt"	=>	"S39",
	"wAs"	=>	"S40",
	"Dam"	=>	"S41",
	"abA"	=>	"S42",
	"sxm"	=>	"S42",
	"xrp"	=>	"S42",
	"md"	=>	"S43",
	"Ams"	=>	"S44",
	"nxxw"	=>	"S45",
	"K"	=>	"S56",
	"sxmty"	=>	"S6",
	"xprS"	=>	"S7",
	"Atf"	=>	"S8",
	"Swty"	=>	"S9",
	"pD"	=>	"T10",
	"sXr"	=>	"T11",
	"zin"	=>	"T11",
	"zwn"	=>	"T11",
	"Ai"	=>	"T12",
	"Ar"	=>	"T12",
	"rwD"	=>	"T12",
	"rwd"	=>	"T12",
	"rs"	=>	"T13",
	"qmA"	=>	"T14",
	"wrrt"	=>	"T17",
	"Sms"	=>	"T18",
	"qs"	=>	"T19",
	"wa"	=>	"T21",
	"sn"	=>	"T22",
	"iH"	=>	"T24",
	"DbA"	=>	"T25",
	"Xr"	=>	"T28",
	"nmt"	=>	"T29",
	"HD"	=>	"T3",
	"sSm"	=>	"T31",
	"nm"	=>	"T34",
	"HDD"	=>	"T6",
	"pd"	=>	"T9",
	"mA"	=>	"U1",
	"it"	=>	"U10",
	"HqAt"	=>	"U11",
	"Sna"	=>	"U13",
	"hb"	=>	"U13",
	"tm"	=>	"U15",
	"biA"	=>	"U16",
	"grg"	=>	"U17",
	"stp"	=>	"U21",
	"mnx"	=>	"U22",
	"Ab"	=>	"U23",
	"Hmt"	=>	"U24",
	"wbA"	=>	"U26",
	"DA"	=>	"U28",
	"rtH"	=>	"U31",
	"zmn"	=>	"U32",
	"ti"	=>	"U33",
	"xsf"	=>	"U34",
	"Hm"	=>	"U36",
	"mxAt"	=>	"U38",
	"mr"	=>	"U6",
	"100"	=>	"V1",
	"arq"	=>	"V12",
	"T"	=>	"V13",
	"iTi"	=>	"V15",
	"TmA"	=>	"V19",
	"XAr"	=>	"V19",
	"mDt"	=>	"V19",
	"sTA"	=>	"V2",
	"10"	=>	"V20",
	"mD"	=>	"V20",
	"mH"	=>	"V22",
	"wD"	=>	"V24",
	"aD"	=>	"V26",
	"H"	=>	"V28",
	"sk"	=>	"V29",
	"wAH"	=>	"V29",
	"sTAw"	=>	"V3",
	"nb"	=>	"V30",
	"k"	=>	"V31",
	"msn"	=>	"V32",
	"sSr"	=>	"V33",
	"idr"	=>	"V37",
	"wA"	=>	"V4",
	"snT"	=>	"V5",
	"sS"	=>	"V6",
	"Sn"	=>	"V7",
	"iab"	=>	"W10",
	"g"	=>	"W11",
	"nzt"	=>	"W11",
	"Hz"	=>	"W14",
	"xnt"	=>	"W17",
	"mi"	=>	"W19",
	"bAs"	=>	"W2",
	"Hnqt"	=>	"W22",
	"nw"	=>	"W24",
	"ini"	=>	"W25",
	"Hb"	=>	"W3",
	"Xnm"	=>	"W9",
	"t"	=>	"X1",
	"di"	=>	"X8",
	"rdi"	=>	"X8",
	"mDAt"	=>	"Y1",
	"mnhd"	=>	"Y3",
	"zS"	=>	"Y3",
	"mn"	=>	"Y5",
	"ibA"	=>	"Y6",
	"zSSt"	=>	"Y8",
	"imi"	=>	"Z11",
	"y"	=>	"Z4",
	"W"	=>	"Z7",

	"<1"	=>	"Ca1",	// cartouche
	"2>"	=>	"Ca2",
	"<2"	=>	"Ca2a",
	"1>"	=>	"Ca1a",
	"<0"	=>	"Ca1",
	"0>"	=>	"Ca2",
	"<h1"	=>	"Cah1",	// horus
	"h1>"	=>	"Cah1a",
	"<h2"	=>	"Cah2",
	"h2>"	=>	"Cah2a",
	"<h3"	=>	"Cah3",
	"h3>"	=>	"Cah3a",
	"<h0"	=>	"Cah1",
	"h0>"	=>	"Cah1a",
	"<"	=>	"Ca1",	// cartouche
	">"	=>	"Ca2",
	"[&"	=>	"Ba16",
	"&]"	=>	"Ba16",
	"[{"	=>	"Ba17",
	"}]"	=>	"Ba17a",
	"[["	=>	"Ba15",
	"]]"	=>	"Ba15a",
	"[\""	=>	"",
	"\"]"	=>	"",
	"[\'"	=>	"",
	"\']"	=>	"",
];
';

}

$maintClass = GenerateTables::class;
require_once RUN_MAINTENANCE_IF_MAIN;
