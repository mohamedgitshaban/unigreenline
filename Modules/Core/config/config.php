<?php

return [
    'name' => 'Core',

    /*
    | Permission groups (see PermissionCatalogue) that are switched off: they are left out of the catalogue, so
    | the role seeder, `production:reset` and the roles API never create or offer them, and the migration
    | 2026_12_25_132151_remove_hr_and_chat_permissions deleted them from existing databases. The routes
    | still check them, which leaves HR and Chat to the Administrator (Gate::before) and refuses everyone
    | else. To switch a group back on, remove it here and run RolePermissionSeeder; the HR and Chat tests
    | do the first part for themselves.
    */
    'retired_permission_groups' => ['hr', 'chat'],
];
