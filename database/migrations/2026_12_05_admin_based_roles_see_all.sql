-- Give every admin-added role based on Administrator (e.g. "Super Admin") everything
-- Administrator has: all sidebar entries and all page/action permissions.
-- Safe to re-run (INSERT IGNORE). Run again after adding new modules if needed.

INSERT IGNORE INTO menu_role_permissions (menu_id, role)
SELECT mrp.menu_id, r.role_name
  FROM menu_role_permissions mrp
  JOIN ims_roles r ON r.base_role = 'Administrator'
 WHERE mrp.role = 'Administrator';

INSERT IGNORE INTO ims_role_permissions (role_name, perm_key)
SELECT r.role_name, p.perm_key
  FROM ims_role_permissions p
  JOIN ims_roles r ON r.base_role = 'Administrator'
 WHERE p.role_name = 'Administrator';
