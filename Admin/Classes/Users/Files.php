<?php
namespace Rowan\Admin\Classes\Users;
use Rowan\Classes\Common;
use Rowan\Admin\Tables\Users as UsersTable;
use Rowan\Exceptions\Exception;


/**
 *
 */
class Files extends Common {


    /**
     * Формирование аватара
     * @param UsersTable $user
     * @return void
     * @throws Exception
     */
    public function generateAvatar(UsersTable $user): void {

        $icon = new \Jdenticon\Identicon();
        $icon->setValue($user->login);
        $icon->setSize(200);

        $file = $icon->getImageData('png');

        $this->modAdmin->tableUsersFiles->insert([
            'ref_id'      => $user->id,
            'name'        => 'avatar.png',
            'size'        => strlen($file),
            'hash'        => md5($file),
            'type'        => 'image/png',
            'object_type' => 'avatar',
            'thumb'       => null,
            'content'     => $file,
        ]);
    }
}