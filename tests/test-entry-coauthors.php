<?php
/**
 * Tests for the entries list's Author column with Co-Authors Plus.
 *
 * @package Newspack_Rolling_Coverage
 */

/**
 * With Co-Authors Plus on for entries, an entry can have several authors,
 * some of them guest authors with no user. The list shows and filters by
 * all of them. Without it, the list reads the entry's WordPress author.
 */
class Test_Entry_Coauthors extends Rolling_Coverage_TestCase {

	/**
	 * Taxonomy the stand-in keeps co-authors in.
	 */
	const TAXONOMY = 'author';

	/**
	 * Coverage the entries belong to.
	 *
	 * @var int
	 */
	private $coverage_id;

	/**
	 * The global Co-Authors Plus object before the test.
	 *
	 * @var mixed
	 */
	private $original_coauthors_plus;

	/**
	 * Create the coverage and log in as someone who can use the list.
	 */
	public function set_up() {
		parent::set_up();
		require_once __DIR__ . '/mocks/co-authors-plus.php';
		$this->original_coauthors_plus = $GLOBALS['coauthors_plus'] ?? null;
		$this->coverage_id             = self::create_coverage();
		self::log_in_as( 'editor' );
	}

	/**
	 * Put the global back.
	 */
	public function tear_down() {
		$GLOBALS['coauthors_plus'] = $this->original_coauthors_plus;
		unregister_taxonomy( self::TAXONOMY );
		parent::tear_down();
	}

	/**
	 * Stand in for Co-Authors Plus, on for entries.
	 *
	 * @return object The stand-in, also set as the global.
	 */
	private static function fake_coauthors_plus() {
		register_taxonomy( self::TAXONOMY, 'rolling_cov_entry' );

		$GLOBALS['coauthors_plus'] = new class() {
			/**
			 * Taxonomy holding the author terms.
			 *
			 * @var string
			 */
			public $coauthor_taxonomy = Test_Entry_Coauthors::TAXONOMY;

			/**
			 * Co-authors by post ID, in byline order.
			 *
			 * @var array
			 */
			public $bylines = [];

			/**
			 * Everyone given a term, by nicename.
			 *
			 * @var array
			 */
			public $coauthors = [];

			/**
			 * Nicenames whose term has no description, as a term has until
			 * Co-Authors Plus fills it in.
			 *
			 * @var string[]
			 */
			public $undescribed = [];

			/**
			 * Whether an entry without author terms is credited to nobody.
			 *
			 * @var bool
			 */
			public $force_guest_authors = false;

			/**
			 * Whether Co-Authors Plus is on for a post type.
			 *
			 * @return bool
			 */
			public function is_post_type_enabled() {
				return true;
			}

			/**
			 * Whether the current user may set bylines.
			 *
			 * @return bool
			 */
			public function current_user_can_set_authors() {
				return true;
			}

			/**
			 * Finds a co-author by nicename.
			 *
			 * @param string $key   Field to search by.
			 * @param string $value Value to search for.
			 * @return object|false
			 */
			public function get_coauthor_by( $key, $value ) {
				return $this->coauthors[ $value ] ?? false;
			}

			/**
			 * Sets a post's co-authors, with a term for each as Co-Authors
			 * Plus writes them: `cap-` and the nicename for a slug, and a
			 * description of the display name, first name, last name, login,
			 * ID and email.
			 *
			 * @param int   $post_id   Post ID.
			 * @param array $coauthors Users and guest authors.
			 * @return bool
			 */
			public function add_coauthors( $post_id, $coauthors ) {
				$this->bylines[ $post_id ] = $coauthors;
				$term_ids                  = [];

				foreach ( $coauthors as $coauthor ) {
					$slug        = 'cap-' . $coauthor->user_nicename;
					$description = implode(
						' ',
						[
							$coauthor->display_name,
							$coauthor->first_name ?? '',
							$coauthor->last_name ?? '',
							$coauthor->user_login,
							$coauthor->ID,
							$coauthor->user_email,
						]
					);

					$this->coauthors[ $coauthor->user_nicename ] = $coauthor;
					$term = get_term_by( 'slug', $slug, $this->coauthor_taxonomy );

					if ( ! $term ) {
						$term = (object) wp_insert_term(
							$coauthor->user_nicename,
							$this->coauthor_taxonomy,
							[
								'slug'        => $slug,
								'description' => in_array( $coauthor->user_nicename, $this->undescribed, true ) ? '' : $description,
							]
						);
					}

					$term_ids[] = (int) $term->term_id;
				}

				wp_set_object_terms( $post_id, $term_ids, $this->coauthor_taxonomy );

				return true;
			}
		};

		return $GLOBALS['coauthors_plus'];
	}

	/**
	 * A guest author as Co-Authors Plus describes one.
	 *
	 * @param int    $id   Profile ID.
	 * @param string $name Display name.
	 * @return object
	 */
	private static function guest_author( $id, $name ) {
		return (object) [
			'ID'            => $id,
			'display_name'  => $name,
			'user_nicename' => sanitize_title( $name ),
			'user_login'    => sanitize_title( $name ) . '-login',
			'user_email'    => 'desk@newsroom.test',
			'type'          => 'guest-author',
		];
	}

	/**
	 * The rows a page-mode request returns.
	 *
	 * @param array $params Query parameters.
	 * @return array[]
	 */
	private function get_rows( array $params = [] ) {
		return self::dispatch( 'GET', "/coverages/{$this->coverage_id}/entries-view", $params )->get_data()['entries'];
	}

	/**
	 * Without Co-Authors Plus the list credits the entry's WordPress author.
	 */
	public function test_entry_is_credited_to_its_author_without_coauthors_plus() {
		$author_id = self::factory()->user->create(
			[
				'role'         => 'author',
				'display_name' => 'Ada Reporter',
			]
		);
		self::create_entry( $this->coverage_id, [ 'post_author' => $author_id ] );

		$row = $this->get_rows()[0];

		$this->assertSame( [ 'Ada Reporter' ], wp_list_pluck( $row['authors'], 'name' ) );
		$this->assertSame( $author_id, $row['authors'][0]['id'] );
	}

	/**
	 * With Co-Authors Plus the list credits every co-author, guest authors
	 * included, in byline order, and still reports the WordPress author.
	 */
	public function test_entry_is_credited_to_all_its_coauthors() {
		$coauthors_plus = self::fake_coauthors_plus();
		$first          = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Ada Reporter',
			]
		);
		$second         = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Ben Editor',
			]
		);
		$entry_id       = self::create_entry( $this->coverage_id, [ 'post_author' => $first->ID ] );
		$coauthors_plus->add_coauthors( $entry_id, [ $second, self::guest_author( 4242, 'Cleo Guest' ), $first ] );

		$row = $this->get_rows()[0];

		$this->assertSame( [ 'Ben Editor', 'Cleo Guest', 'Ada Reporter' ], wp_list_pluck( $row['authors'], 'name' ) );
		$this->assertSame( 4242, $row['authors'][1]['id'] );
		$this->assertSame( $first->ID, $row['author']['id'], 'The WordPress author should still be reported.' );
	}

	/**
	 * The Author filter finds an entry by any of its co-authors: a user who
	 * isn't its WordPress author, or a guest author.
	 *
	 * @dataProvider coauthor_searches
	 *
	 * @param string   $search       Filter text.
	 * @param string[] $matches      Which entries it should list.
	 * @param bool     $force_guests Whether Co-Authors Plus forces guest authors.
	 */
	public function test_author_filter_matches_any_coauthor( $search, $matches, $force_guests = false ) {
		$coauthors_plus                      = self::fake_coauthors_plus();
		$coauthors_plus->force_guest_authors = $force_guests;
		$first          = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Ada Reporter',
			]
		);
		$second         = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Ben Editor',
				'user_email'   => 'ben@newsroom.test',
			]
		);
		// Found by its slug alone.
		$coauthors_plus->undescribed = [ $second->user_nicename ];
		$entries                     = [
			'shared' => self::create_entry( $this->coverage_id, [ 'post_author' => $first->ID ] ),
			'solo'   => self::create_entry( $this->coverage_id, [ 'post_author' => $first->ID ] ),
			// Saved before Co-Authors Plus was on, so it has no author terms.
			'older'  => self::create_entry( $this->coverage_id, [ 'post_author' => $second->ID ] ),
		];
		$coauthors_plus->add_coauthors( $entries['shared'], [ $first, $second, self::guest_author( 4242, 'Cleo Guest' ) ] );
		$coauthors_plus->add_coauthors( $entries['solo'], [ $first ] );

		$expected = array_map(
			function ( $key ) use ( $entries ) {
				return $entries[ $key ];
			},
			$matches
		);

		$this->assertEqualsCanonicalizing( $expected, wp_list_pluck( $this->get_rows( [ 'author' => $search ] ), 'id' ) );
	}

	/**
	 * A user linked to a guest author is listed under the guest author's
	 * name, so the filter finds their entry by that name and not the user's.
	 */
	public function test_author_filter_matches_a_linked_guest_author_by_the_name_listed() {
		$coauthors_plus = self::fake_coauthors_plus();
		$user           = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Dana Writer',
			]
		);
		$profile        = self::guest_author( 4343, 'D. W. Penname' );
		// Co-Authors Plus resolves the user's own term to the linked profile.
		$profile->user_nicename = $user->user_nicename;
		$entry_id               = self::create_entry( $this->coverage_id, [ 'post_author' => $user->ID ] );
		$coauthors_plus->add_coauthors( $entry_id, [ $profile ] );

		$this->assertSame( [], wp_list_pluck( $this->get_rows( [ 'author' => 'Dana' ] ), 'id' ), 'The name the list does not show should find nothing.' );
		$this->assertSame( [ $entry_id ], wp_list_pluck( $this->get_rows( [ 'author' => 'Penname' ] ), 'id' ) );
	}

	/**
	 * Filter text and the entries it should list.
	 *
	 * @return array[]
	 */
	public function coauthor_searches() {
		return [
			'the WordPress author'        => [ 'Ada', [ 'shared', 'solo' ] ],
			'a second co-author'          => [ 'Ben', [ 'shared', 'older' ] ],
			'a guest author'              => [ 'Cleo', [ 'shared' ] ],
			'nobody credited on an entry' => [ 'Zed', [] ],
			// The list shows names, so text found only in what else Co-Authors
			// Plus keeps about a co-author would list rows it then hides.
			'an email, not a name'        => [ 'newsroom.test', [] ],
			'a login, not a name'         => [ 'guest-login', [] ],
			'no terms, guests forced'     => [ 'Ben', [ 'shared' ], true ],
		];
	}
}
