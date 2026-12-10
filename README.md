# XOOCH · Sistema de Administración de Redes Comunitarias (Windows)

Aplicación portable de gestión local para redes comunitarias con **PHP**, **SQLite** y **MikroTik RouterOS API v7**, desarrollada por el **Colectivo Yum Kaax** para operar en entornos comunitarios sin depender de servidores externos.

## Instalación en Windows (1 clic desde Releases)
1. Entra a la sección **[Releases](../../releases)** y descarga **`XOOCH_Instalador_Comunitario.zip`**.
2. Descomprime el archivo en cualquier carpeta de tu PC (Escritorio, documentos o unidad local).
3. Abre **`XOOCH.exe`** y pulsa **Iniciar**.
4. Entra en tu navegador a `http://127.0.0.1:8085` (acceso inicial: `admin` / `rama1234` — cámbiala de inmediato en **Seguridad**).

## Características
* Gestión de fichas Hotspot, clientes residenciales y nodos MikroTik con cifrado `AES-256-CBC` + `HMAC-SHA256`.
* Portabilidad total en cualquier ruta del equipo y borrado seguro (`PRAGMA secure_delete = ON`).
* Política híbrida de respaldos: conserva siempre al menos 10 copias y depura excedentes mayores a 15 días.