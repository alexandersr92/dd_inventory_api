<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Uuids;
use App\Traits\Multitenantable;
use Illuminate\Support\Str;

class Category extends Model
{
    use HasFactory;
    use Uuids;
    use Multitenantable;

    protected $guarded = [];

    protected $fillable = [
        'name',
        'slug',
        'organization_id',
        'parent_id',
        'level',
        'sort_order',
        'status',
    ];

    protected $appends = [
        'full_path',
    ];

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($category) {
            if (empty($category->slug)) {
                $category->slug = Str::slug($category->name);
            }

            if ($category->parent_id) {
                $parent = static::withoutGlobalScopes()->find($category->parent_id);
                $category->level = $parent ? $parent->level + 1 : 1;
            } else {
                $category->level = 1;
            }
        });
    }

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id')
            ->orderBy('sort_order', 'asc')
            ->orderBy('name', 'asc');
    }

    public function allChildren()
    {
        return $this->children()->with('allChildren');
    }

    public function products()
    {
        return $this->hasMany(Product::class, 'category_id');
    }

    public function legacyProducts()
    {
        return $this->belongsToMany(Product::class);
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Compute full path like "Ropa > Camisas > Manga corta"
     */
    public function getFullPathAttribute(): string
    {
        $names = [$this->name];
        $current = $this;

        while ($current->parent_id) {
            // Use relation if already loaded, otherwise fetch
            if ($current->relationLoaded('parent') && $current->parent) {
                $current = $current->parent;
            } else {
                $current = static::withoutGlobalScopes()->find($current->parent_id);
            }

            if (!$current) {
                break;
            }
            array_unshift($names, $current->name);
        }

        return implode(' > ', $names);
    }

    /**
     * Resolve a category by either full path ("Ropa > Camisas") or single name.
     */
    public static function resolveByPathOrName(string $input, string $organizationId): ?self
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }

        // 1. If path contains '>'
        if (str_contains($input, '>')) {
            $parts = array_values(array_filter(array_map('trim', explode('>', $input)), 'strlen'));
            if (empty($parts)) {
                return null;
            }

            $currentParentId = null;
            $currentCategory = null;

            foreach ($parts as $partName) {
                $found = static::inBranch($partName, $organizationId, $currentParentId)->first();
                if (!$found) {
                    return null;
                }

                $currentParentId = $found->id;
                $currentCategory = $found;
            }

            return $currentCategory;
        }

        // 2. Exact match by name (case-insensitive)
        $candidates = static::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($input)])
            ->get();

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        // If multiple candidates with same name in different branches, return root one if any
        $root = $candidates->firstWhere('parent_id', null);
        if ($root) {
            return $root;
        }

        return $candidates->first();
    }

    public static function isValidImportPath(string $path): bool
    {
        foreach (explode('>', $path) as $part) {
            $name = trim($part);
            if ($name === '' || mb_strlen($name) > 255) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve each branch or create it inside the purchase transaction.
     */
    public static function findOrCreatePath(string $path, string $organizationId): self
    {
        $category = null;
        foreach (explode('>', $path) as $part) {
            $name = trim($part);
            $parentId = $category?->id;
            $category = static::inBranch($name, $organizationId, $parentId)->lockForUpdate()->first()
                ?? static::create([
                    'organization_id' => $organizationId,
                    'parent_id' => $parentId,
                    'name' => $name,
                    'slug' => Str::limit(Str::slug($name), 255, ''),
                    'status' => 'active',
                ]);
        }

        return $category;
    }

    private static function inBranch(string $name, string $organizationId, ?string $parentId): Builder
    {
        return static::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('parent_id', $parentId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)]);
    }
}
