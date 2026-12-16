<?php

namespace BradTipper\DataObjectJson\Extensions;

use BradTipper\DataObjectJson\Sync\RecordState;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Optional, applied by the project to its managed classes: in the CMS, the fields a file sets are read-only and the
 * record cannot be deleted. Classes should add their own fields in `beforeUpdateCMSFields` so they are locked too.
 *
 * @extends Extension<DataObject>
 */
class ManagedRecordExtension extends Extension
{
    protected function updateCMSFields(FieldList $fields): void
    {
        $state = RecordState::forRecord($this->owner);
        if (!$state) {
            return;
        }
        foreach (array_filter(explode(',', (string) $state->LockedFields)) as $name) {
            $field = $fields->dataFieldByName($name) ?? $fields->dataFieldByName($name . 'ID');
            if ($field) {
                $fields->replaceField($field->getName(), $field->performReadonlyTransformation());
            }
        }
        $source = Convert::raw2xml($state->Source);
        $notice = LiteralField::create(
            'ManagedRecordNotice',
            '<div class="alert alert-info" role="status"><strong>This record is configured in code.</strong> '
            . "It comes from <code>$source</code> and is rebuilt on every deploy. Edit the file and deploy to change it.</div>"
        );
        $fields->hasTabSet() ? $fields->findOrMakeTab('Root.Main')->unshift($notice) : $fields->unshift($notice);
    }

    public function canDelete(?Member $member = null): ?bool
    {
        return RecordState::forRecord($this->owner) ? false : null;
    }

    public function canArchive(?Member $member = null): ?bool
    {
        return RecordState::forRecord($this->owner) ? false : null;
    }
}
