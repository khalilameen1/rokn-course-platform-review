<?php

namespace App\Models;

use App\Support\ManagedContentPage;
use App\Traits\RecordsStaffChanges;
use App\Traits\ResolvesLocalizedAttributes;
use Illuminate\Database\Eloquent\Model;

class About extends Model
{
    use RecordsStaffChanges;
    use ResolvesLocalizedAttributes;

    public function __construct(array $attributes = [])
    {
        $this->fillable(ManagedContentPage::fields());
        parent::__construct($attributes);
    }

    public function getAboutAttribute()
    {
        return $this->localizedValue('about_ar', 'about_en');
    }

    public function getprivacyAttribute()
    {
        return $this->localizedValue('privacy_ar', 'privacy_en');
    }

    public function getPolicyAttribute()
    {
        return $this->localizedValue('policy_ar', 'policy_en');
    }
}
