@echo off
REM ====================================================================
REM  BeyondTheStay - start the site
REM
REM  Double-click this file. It starts PHP's built-in web server and
REM  opens the site in your browser.
REM
REM  Leave the black window open while you are using the site. Closing
REM  it stops the server - that is what "localhost refused to connect"
REM  means when you see it.
REM ====================================================================

title BeyondTheStay - server running - DO NOT CLOSE
color 0A

set PHP=C:\xampp\php\php.exe
set ROOT=%~dp0public
set PORT=8000

echo.
echo   ================================================
echo     BeyondTheStay
echo   ================================================
echo.

REM --- Is PHP where we expect it? --------------------------------------
if not exist "%PHP%" (
    echo   ERROR: PHP not found at %PHP%
    echo.
    echo   XAMPP is probably installed somewhere else. Open this file in
    echo   Notepad and change the PHP line near the top to match.
    echo.
    pause
    exit /b 1
)

REM --- Is MySQL running? ------------------------------------------------
REM  The site needs it. Without it every page dies on a database error,
REM  which looks like a broken application rather than a stopped service.
netstat -an | find ":3306" | find "LISTENING" >nul
if errorlevel 1 (
    echo   WARNING: MySQL does not appear to be running.
    echo.
    echo   Open the XAMPP Control Panel and press Start next to MySQL,
    echo   then run this file again. Carrying on without it will give
    echo   you a database error on every page.
    echo.
    pause
)

REM --- Is something already on the port? --------------------------------
netstat -an | find ":%PORT%" | find "LISTENING" >nul
if not errorlevel 1 (
    echo   Port %PORT% is already in use - the server may already be
    echo   running in another window. Opening the browser instead.
    echo.
    start "" "http://localhost:%PORT%"
    timeout /t 3 >nul
    exit /b 0
)

echo   Starting on http://localhost:%PORT%
echo   Opening your browser...
echo.
echo   KEEP THIS WINDOW OPEN. Close it to stop the server.
echo.

REM  Open the browser a moment after the server starts, so the first
REM  request does not arrive before PHP is listening.
start "" cmd /c "timeout /t 2 >nul && start http://localhost:%PORT%"

"%PHP%" -S localhost:%PORT% -t "%ROOT%"

echo.
echo   Server stopped.
pause
