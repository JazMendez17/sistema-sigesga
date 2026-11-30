# SIGESGA para Android

Esta aplicación Android muestra el sitio publicado en `https://www.sigesga.com` mediante WebView. Requiere conexión a internet y no incluye el servidor Laravel ni su base de datos dentro del APK.

## Abrir y compilar

1. Abre esta carpeta (`android`) en Android Studio.
2. Deja que Gradle sincronice el proyecto.
3. Selecciona **Build > Build App Bundle(s) / APK(s) > Build APK(s)**.

También puedes compilar desde una terminal con `gradlew.bat assembleDebug`. El APK de depuración se genera en `app/build/outputs/apk/debug/app-debug.apk`.

La aplicación tiene el identificador `com.sigesga.app`. El APK de depuración sirve para instalar y probar; para distribuirla se debe generar y proteger un APK firmado de lanzamiento desde Android Studio.
