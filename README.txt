P.S Taborlupa Architectural Services ONLINE PWA - SETUP
1. Install XAMPP and VS Code.
2. Copy this folder to C:\\xampp\\htdocs\\
3. Start Apache and MySQL.
4. Open phpMyAdmin and import database.sql.
5. Edit config.php database credentials (default XAMPP: localhost / P.S Taborlupa Architectural Services / root / blank password).
6. Visit http://localhost/P.S Taborlupa Architectural Services_Online_PWA/register.php and register the first account.
7. Promote it to Admin in phpMyAdmin SQL:
   UPDATE users SET role='admin' WHERE email='YOUR-EMAIL';
8. Login at http://localhost/P.S Taborlupa Architectural Services_Online_PWA/login.php.
9. For online hosting, upload files to a PHP/MySQL host, import database.sql, update config.php with hosting DB credentials, enable HTTPS, then register/promote the first admin.
10. PWA install: open the HTTPS website in a supported browser and choose Install app / Add to Home Screen.

ONLINE-ONLY BEHAVIOR
- All login, projects, document upload/download, and forms require internet.
- PWA install icon and app shell caching are supported, but business data is not available offline.
- Use HTTPS online. Protect config.php and uploads. Back up MySQL and uploaded files regularly.
- This is a starter project. Before real office use, add audit logs, password reset, upload malware scanning, stricter document access permissions, backups, and production security review.
