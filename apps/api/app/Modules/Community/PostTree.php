<?php

namespace App\Modules\Community;

use App\Modules\Community\Models\Post;
use Closure;

/**
 * Menyusun balasan sebagai pohon berurutan. Yang disembunyikan tampil sebagai tempat kosong bila
 * masih punya balasan yang terlihat, dan hilang bila tidak.
 */
class PostTree
{
    /**
     * @param  list<Post>  $roots
     * @param  Closure(Post): bool  $masked  isi tidak boleh dilihat
     * @param  Closure(Post): bool  $blocked  penulisnya diblokir pembaca; selalu diberi tempat
     * @param  Closure(Post, bool, bool): array  $shape
     * @return list<array>
     */
    public function build(array $roots, Closure $masked, Closure $blocked, Closure $shape): array
    {
        $children = collect();
        $level = collect($roots)->pluck('id');
        while ($level->isNotEmpty()) {
            $next = Post::query()->whereIn('parent_id', $level)->orderBy('id')->get();
            $children = $children->concat($next);
            $level = $next->pluck('id');
        }
        $byParent = $children->groupBy('parent_id');

        $walk = function (Post $post) use (&$walk, $byParent, $masked, $blocked, $shape): array {
            $post->loadMissing('author');
            $below = collect($byParent[$post->id] ?? [])->flatMap(fn (Post $child) => $walk($child))->all();
            $isMasked = $masked($post);

            return $isMasked && $below === [] ? [] : [$shape($post, $isMasked, $blocked($post)), ...$below];
        };

        return collect($roots)->flatMap(fn (Post $post) => $walk($post))->all();
    }
}
