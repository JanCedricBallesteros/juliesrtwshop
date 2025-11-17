# test_predict.py - Test the prediction script with multiple images
import os
import subprocess

def test_prediction_script():
    print("🧪 Testing Fashion Classification Inference Script")
    print("=" * 55)
    
    # Test images from different categories
    test_images = [
        ("data/shirts/10003.jpg", "shirts"),
        ("data/pants/10004.jpg", "pants"), 
        ("data/dresses/10016.jpg", "dresses"),
    ]
    
    # Check if we have any accessories to test
    accessories_path = "data/accessories"
    if os.path.exists(accessories_path):
        accessories_files = [f for f in os.listdir(accessories_path) if f.lower().endswith(('.jpg', '.jpeg', '.png'))]
        if accessories_files:
            test_images.append((f"data/accessories/{accessories_files[0]}", "accessories"))
    
    print(f"Testing {len(test_images)} images:")
    print("-" * 30)
    
    for i, (image_path, expected) in enumerate(test_images, 1):
        if os.path.exists(image_path):
            print(f"\n🖼️  Test {i}: {os.path.basename(image_path)} (Expected: {expected})")
            print("=" * 50)
            
            # Run the prediction script
            try:
                result = subprocess.run([
                    "python", "ml_model/predict.py", image_path
                ], capture_output=True, text=True, cwd=".", shell=True)
                
                if result.returncode == 0:
                    output_lines = result.stdout.strip().split('\n')
                    
                    # Find the final result line
                    final_result = None
                    for line in output_lines:
                        if line.startswith("Final Result:"):
                            final_result = line.replace("Final Result: ", "")
                            break
                    
                    if final_result:
                        # Check if prediction matches expected
                        predicted_category = final_result.split()[-2]  # Get category from result
                        is_correct = predicted_category.lower() == expected.lower()
                        status = "✅ CORRECT" if is_correct else "❌ INCORRECT"
                        
                        print(f"   {status}")
                        print(f"   Result: {final_result}")
                    else:
                        print("   ⚠️  Could not parse final result")
                        print(f"   Output: {result.stdout[-200:]}")  # Last 200 chars
                else:
                    print(f"   ❌ Error running prediction:")
                    print(f"   {result.stderr}")
            
            except Exception as e:
                print(f"   ❌ Exception: {e}")
        else:
            print(f"\n❌ Test {i}: Image not found: {image_path}")
    
    print(f"\n🎉 Testing Complete!")
    print(f"\nℹ️  Usage Examples:")
    print(f"   python ml_model/predict.py data/shirts/10003.jpg")
    print(f"   python ml_model/predict.py data/pants/10004.jpg")
    print(f"   python ml_model/predict.py path/to/your/image.jpg")

if __name__ == "__main__":
    test_prediction_script()