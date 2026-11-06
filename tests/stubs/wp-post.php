<?php

// Runtime stand-ins for unit tests that pass posts around. Static analysis uses the WordPress stubs.

if (!class_exists('WP_Post')) {
    final class WP_Post
    {
        public int $ID = 0;
        public string $post_title = '';
        public string $post_content = '';
        public string $post_excerpt = '';
        public string $post_status = 'publish';
        public string $post_type = 'post';
        public string $post_password = '';
        public int $post_parent = 0;

        public function __construct(object $post)
        {
            foreach (get_object_vars($post) as $key => $value) {
                $this->$key = $value;
            }
        }
    }
}

if (!class_exists('WP_Term')) {
    final class WP_Term
    {
        public int $term_id = 0;
        public string $name = '';
        public string $slug = '';
        public string $taxonomy = '';

        public function __construct(object $term)
        {
            foreach (get_object_vars($term) as $key => $value) {
                $this->$key = $value;
            }
        }
    }
}

foreach (['OBJECT' => 'OBJECT', 'ARRAY_A' => 'ARRAY_A', 'ARRAY_N' => 'ARRAY_N'] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}
