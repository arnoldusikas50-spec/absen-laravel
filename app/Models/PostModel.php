<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Tabel: post
 */
class PostModel extends Model
{
    protected $table = 'post';

    protected $primaryKey = 'id_post';

    protected $fillable = [
    ];

    public $timestamps = false;

    /** @return array<int, \stdClass> */
    public function getPostForUser(string|int|null $kepada, string|int|null $kelas = null, ?int $limit = null, ?int $offset = null): array
    {
        $builder = DB::table('post as a');
        $builder->selectRaw('a.*, b.nama_guru, b.foto, (SELECT COUNT(post_comments.id_comment) FROM post_comments WHERE a.id_post = post_comments.id_post) AS jml');
        $builder->leftJoin('master_guru as b', 'a.dari', '=', 'b.id_guru');

        // If kepada is '0', show all posts (for admin)
        // Otherwise, filter by kepada and kelas
        if ($kepada !== '0' && $kepada !== 0 && $kepada !== null) {
            // Remove quotes from kepada if present (e.g., "'siswa'" -> "siswa")
            $kepadaClean = trim((string) $kepada, "'\"");

            // Build proper LIKE conditions for JSON array search.
            // padanannya, jadi karakter LIKE (backslash, %, _) di-escape
            // manual dengan backslash (escape default MySQL).
            $escapeLike = static fn ($value) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $value);
            $whereClause = '(a.kepada LIKE ?)';
            $bindings = ['%'.$escapeLike($kepadaClean).'%'];

            // Add kelas condition if kelas is valid (not 0 or null)
            if ($kelas && $kelas != 0) {
                $whereClause .= ' OR (a.kepada LIKE ?)';
                $bindings[] = '%'.$escapeLike($kelas).'%';
            }

            $builder->whereRaw($whereClause, $bindings);
        }
        // If kepada is '0' (admin), no filter is applied - show all posts

        $builder->orderBy('a.updated', 'desc');
        if ($limit != null) {
            $builder->limit($limit)->offset((int) $offset);
        }

        return $builder->get()->all();
    }

    /** @return array<int, \stdClass> */
    public function getIdComments(int $id_post): array
    {
        $builder = DB::table('post_comments');
        $builder->select('id_comment');
        $builder->where('id_post', $id_post);

        return $builder->get()->all();
    }

    /**
     * @param  int|array<int, int>  $id_comment
     * @return array<int, \stdClass>
     */
    public function getIdReplies(int|array $id_comment): array
    {
        $builder = DB::table('post_reply');
        $builder->select('id_reply');
        if (is_array($id_comment)) {
            $builder->whereIn('id_comment', $id_comment);
        } else {
            $builder->where('id_comment', $id_comment);
        }

        return $builder->get()->all();
    }
}
