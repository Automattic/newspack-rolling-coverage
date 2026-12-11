<?php
/**
 * Tests for the entries list's Author column with Co-Authors Plus.
 *
 * @package Newspack_Rolling_Coverage
 */

/**
 * With Co-Authors Plus on for entries, an entry can have several authors,
 * some of them guest authors with no user. The list shows all of them and
 * offers them in its Author filter. Without it, the list reads the entry's
 * WordPress author. Which entries a co-author's name finds is Co-Authors
 * Plus's own rewrite of the `author_name` query, so it isn't tested here.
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
			 * Plus writes them: `cap-` and the nicename for a slug.
			 *
			 * @param int   $post_id   Post ID.
			 * @param array $coauthors Users and guest authors.
			 * @return bool
			 */
			public function add_coauthors( $post_id, $coauthors ) {
				$this->bylines[ $post_id ] = $coauthors;
				$term_ids                  = [];

				foreach ( $coauthors as $coauthor ) {
					$slug = 'cap-' . $coauthor->user_nicename;

					$this->coauthors[ $coauthor->user_nicename ] = $coauthor;
					$term = get_term_by( 'slug', $slug, $this->coauthor_taxonomy );

					if ( ! $term ) {
						$term = (object) wp_insert_term( $coauthor->user_nicename, $this->coauthor_taxonomy, [ 'slug' => $slug ] );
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
			'type'          => 'guest-author',
		];
	}

	/**
	 * What a page-mode request returns.
	 *
	 * @param array $params Query parameters.
	 * @return array
	 */
	private function get_page( array $params = [] ) {
		return self::dispatch( 'GET', "/coverages/{$this->coverage_id}/entries-view", $params )->get_data();
	}

	/**
	 * The rows a page-mode request returns.
	 *
	 * @param array $params Query parameters.
	 * @return array[]
	 */
	private function get_rows( array $params = [] ) {
		return $this->get_page( $params )['entries'];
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
		$this->assertSame( get_userdata( $author_id )->user_nicename, $row['authors'][0]['slug'] );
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
	 * The Author filter takes one person's nicename and lists their entries.
	 * A nicename nobody has lists nothing, not the entries without an author.
	 */
	public function test_author_filter_lists_one_persons_entries() {
		$ada    = self::factory()->user->create_and_get( [ 'role' => 'author' ] );
		$ben    = self::factory()->user->create_and_get( [ 'role' => 'author' ] );
		$by_ada = self::create_entry( $this->coverage_id, [ 'post_author' => $ada->ID ] );
		self::create_entry( $this->coverage_id, [ 'post_author' => $ben->ID ] );
		self::create_entry( $this->coverage_id, [ 'post_author' => 0 ] );

		$this->assertSame( [ $by_ada ], wp_list_pluck( $this->get_rows( [ 'author' => $ada->user_nicename ] ), 'id' ) );
		$this->assertSame( [], $this->get_rows( [ 'author' => 'nobody-by-this-name' ] ) );
	}

	/**
	 * The Author filter offers the coverage's own authors, by name, whatever
	 * the request filters by: not other coverages', nor a trashed entry's.
	 */
	public function test_page_lists_the_coverages_authors() {
		$names = [];

		foreach ( [ 'Zoe Last', 'Ada First', 'Elsewhere', 'Trashed' ] as $name ) {
			$names[ $name ] = self::factory()->user->create(
				[
					'role'         => 'author',
					'display_name' => $name,
				]
			);
		}

		self::create_entry( $this->coverage_id, [ 'post_author' => $names['Zoe Last'] ] );
		self::create_entry( $this->coverage_id, [ 'post_author' => $names['Ada First'] ] );
		self::create_entry( $this->coverage_id, [ 'post_author' => $names['Ada First'] ] );
		self::create_entry( self::create_coverage(), [ 'post_author' => $names['Elsewhere'] ] );
		wp_trash_post( self::create_entry( $this->coverage_id, [ 'post_author' => $names['Trashed'] ] ) );

		$page = $this->get_page( [ 'author' => get_userdata( $names['Zoe Last'] )->user_nicename ] );

		$this->assertSame( [ 'Ada First', 'Zoe Last' ], wp_list_pluck( $page['authors'], 'name' ) );
		$this->assertSame( get_userdata( $names['Ada First'] )->user_nicename, $page['authors'][0]['slug'] );
	}

	/**
	 * With Co-Authors Plus the filter offers every co-author, and the author
	 * of an entry Co-Authors Plus has no terms for, unless it is set to
	 * credit nobody for such an entry.
	 *
	 * @dataProvider guest_author_settings
	 *
	 * @param bool     $force_guests Whether Co-Authors Plus forces guest authors.
	 * @param string[] $expected     Names the filter should offer.
	 */
	public function test_page_lists_the_coverages_coauthors( $force_guests, $expected ) {
		$coauthors_plus                      = self::fake_coauthors_plus();
		$coauthors_plus->force_guest_authors = $force_guests;
		$ada                                 = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Ada Reporter',
			]
		);
		$ben                                 = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Ben Editor',
			]
		);
		$dee                                 = self::factory()->user->create_and_get(
			[
				'role'         => 'author',
				'display_name' => 'Dee Earlier',
			]
		);

		// Credited to Ben and a guest author, though Ada is its WordPress author.
		$coauthors_plus->add_coauthors(
			self::create_entry( $this->coverage_id, [ 'post_author' => $ada->ID ] ),
			[ $ben, self::guest_author( 4242, 'Cleo Guest' ) ]
		);
		// Saved before Co-Authors Plus was on, so it has no author terms.
		self::create_entry( $this->coverage_id, [ 'post_author' => $dee->ID ] );

		$this->assertSame( $expected, wp_list_pluck( $this->get_page()['authors'], 'name' ) );
	}

	/**
	 * Whether guest authors are forced, and the names the filter offers.
	 *
	 * @return array[]
	 */
	public function guest_author_settings() {
		return [
			'entries without terms credit their author' => [ false, [ 'Ben Editor', 'Cleo Guest', 'Dee Earlier' ] ],
			'entries without terms credit nobody'       => [ true, [ 'Ben Editor', 'Cleo Guest' ] ],
		];
	}
}
