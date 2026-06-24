# Platforma web configurabila

## Tehnologii folosite

- PHP 
- SQLite 
- Vanilla JavaScript, HTML5, CSS3
- Apache cu mod_rewrite (.htaccess)
- Template-uri HTML5UP (CCA 3.0)

## Cerinte

- XAMP Pe suficient pentru a rula proiectul.

## Rulare

1. Copiaza continutul proiectului in xampp\htdocs
2. Seteaza radacina pe folderul public/ in xampp\apache\conf\httpd.conf:

   DocumentRoot ".../xampp/htdocs/public"
   <Directory ".../xampp/htdocs/public">
       AllowOverride All	
       Require all granted
   </Directory>

3. Restart Apache din XAMPP.

4. Deschide http://localhost
