@echo off
echo Starting batch embedding generation for all products...
echo This may take several minutes depending on the number of products.
echo.

cd /d "C:\xampp\htdocs\_Capstone"

rem Check if Python environment exists
if not exist "env\Scripts\python.exe" (
    echo ERROR: Python environment not found at env\Scripts\python.exe
    echo Please make sure the virtual environment is set up correctly.
    pause
    exit /b 1
)

rem Check if the embedding script exists
if not exist "ml_model\extract_embeddings.py" (
    echo ERROR: Embedding script not found at ml_model\extract_embeddings.py
    pause
    exit /b 1
)

echo Running embedding generation script...
echo.

rem Run the PHP script to generate embeddings
php generate_product_embeddings.php

echo.
echo Embedding generation complete!
echo.
pause