@echo off
title Clip Studio
cd /d "%~dp0"

echo.
echo  ===============================
echo        CLIP STUDIO
echo  ===============================
echo.

rem ---- 1. Node.js -------------------------------------------------
where node >nul 2>nul
if errorlevel 1 goto install_node
node -e "process.exit(+process.versions.node.split('.')[0] < 22 ? 1 : 0)"
if errorlevel 1 goto install_node
goto deps

:install_node
echo  O Node.js (versao 22 ou mais nova) nao foi encontrado.
echo  Instalando automaticamente com o winget...
echo.
winget install -e --id OpenJS.NodeJS.LTS --accept-source-agreements --accept-package-agreements
if errorlevel 1 (
  echo.
  echo  Nao foi possivel instalar automaticamente.
  echo  Baixe e instale a versao LTS em https://nodejs.org e depois abra este arquivo de novo.
  start "" https://nodejs.org
  pause
  exit /b 1
)
echo.
echo  Node.js instalado! FECHE esta janela e de dois cliques em
echo  "Iniciar Clip Studio" de novo para continuar.
pause
exit /b 0

rem ---- 2. Componentes (so na primeira vez ou apos atualizar) -------
:deps
if not exist "node_modules\.installed-lock.json" goto install_deps
fc /b "package-lock.json" "node_modules\.installed-lock.json" >nul 2>nul
if errorlevel 1 goto install_deps
goto start

:install_deps
echo  Instalando componentes. So acontece na primeira vez e pode levar
echo  alguns minutos...
echo.
call npm ci --no-audit --no-fund
if errorlevel 1 (
  echo.
  echo  Falha ao instalar os componentes. Verifique a internet e tente de novo.
  pause
  exit /b 1
)
copy /y "package-lock.json" "node_modules\.installed-lock.json" >nul

rem ---- 3. Iniciar -------------------------------------------------
:start
echo.
echo  Abrindo o Clip Studio no navegador...
echo  Na primeira vez ele baixa o transcritor (Whisper) e o yt-dlp; aguarde.
echo  Deixe esta janela aberta enquanto usa. Para encerrar, feche-a.
echo.
set OPEN_BROWSER=1
call npm start
pause
